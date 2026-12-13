<?php

declare(strict_types=1);

namespace App\Services\Rust;

use App\DTOs\Finance\ChainVerificationResultDTO;
use App\DTOs\Finance\LedgerChainEntryDTO;
use App\Enums\Finance\ChainVerificationStatus;
use App\Enums\Finance\EntryType;
use FFI;
use FFI\CData;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Ponte para rust/ledger_engine (HMAC-SHA256 encadeado do ledger).
 *
 * Com a biblioteca nativa carregada via FFI, o cálculo roda em Rust; sem ela (FFI desabilitado,
 * por exemplo `ffi.enable=preload` no PHP-FPM, ou .so ausente/incompatível) o fallback em PHP
 * produz exatamente o mesmo resultado, byte a byte.
 */
final readonly class RustLedgerBridge
{
    private const string CDEF = <<<'C'
        int32_t compute_entry_hash(int64_t wallet_id, uint64_t amount_cents, int64_t balance_after_cents,
            uint8_t entry_type, const char *previous_hash, const char *secret_key, size_t secret_key_len,
            uint8_t *out_hash);
        int32_t verify_ledger_batch(int64_t wallet_id, size_t count, const char *amounts, const char *types,
            const char *balances_after, const char *hashes, const char *secret_key, size_t secret_key_len,
            int64_t initial_balance, const char *initial_previous_hash, int64_t *out_final_balance,
            uint8_t *out_last_hash, size_t *out_failed_index);
        uint32_t ledger_engine_abi_version(void);
        C;

    private const int ABI_VERSION = 1;

    private const string DOMAIN_TAG = 'LEDGERv1';

    private const string GENESIS_HASH = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    private const int LE_OK = 0;

    private const int LE_BALANCE_MISMATCH = 1;

    private const int LE_HASH_MISMATCH = 2;

    private const int LE_ERR_OVERFLOW = -3;

    private ?FFI $ffi;

    public function __construct(
        #[SensitiveParameter]
        private string $secretKey,
        ?string $libraryPath,
        bool $preferNative = true,
    ) {
        $this->ffi = $preferNative ? self::load($libraryPath) : null;
    }

    public function isNative(): bool
    {
        return $this->ffi !== null;
    }

    public function engine(): string
    {
        return $this->isNative() ? 'rust-ffi' : 'php';
    }

    /**
     * @return string hash hex (64 caracteres)
     */
    public function computeEntryHash(
        int $walletId,
        EntryType $type,
        int $amountCents,
        int $balanceAfterCents,
        ?string $previousHash,
    ): string {
        $this->assertKey();
        if ($amountCents < 0) {
            throw new InvalidArgumentException('amount_cents não pode ser negativo.');
        }
        $previous = self::decodeHash($previousHash);

        if ($this->ffi === null) {
            return bin2hex($this->hmac($walletId, $type, $amountCents, $balanceAfterCents, $previous ?? self::GENESIS_HASH));
        }

        $out = self::allocate($this->ffi, 'uint8_t[32]');
        $code = $this->ffi->compute_entry_hash(
            $walletId, $amountCents, $balanceAfterCents, self::typeByte($type),
            $previous, $this->secretKey, strlen($this->secretKey), $out,
        );

        if ($code !== self::LE_OK) {
            throw new RuntimeException("ledger_engine.compute_entry_hash falhou (código {$code}).");
        }

        return bin2hex(FFI::string($out, 32));
    }

    /**
     * Revalida um lote contíguo da cadeia de uma carteira a partir do estado anterior
     * (saldo e hash do último lançamento já verificado), permitindo verificar em lotes.
     *
     * @param  list<LedgerChainEntryDTO>  $entries
     */
    public function verifyChain(int $walletId, array $entries, int $initialBalance, ?string $initialPreviousHash): ChainVerificationResultDTO
    {
        $this->assertKey();

        $missing = null;
        foreach ($entries as $index => $entry) {
            if ($entry->entryHash === null) {
                $missing = $index;
                break;
            }
        }

        $signed = $missing === null ? $entries : array_slice($entries, 0, $missing);
        $result = $this->verifySigned($walletId, $signed, $initialBalance, $initialPreviousHash);

        if ($missing !== null && $result->isValid()) {
            return new ChainVerificationResultDTO(ChainVerificationStatus::MISSING_HASH, $missing, $result->finalBalanceCents, $result->lastHash);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['engine' => $this->engine(), 'secretKey' => '[redacted]'];
    }

    /**
     * @param  list<LedgerChainEntryDTO>  $entries  todos com entryHash preenchido
     */
    private function verifySigned(int $walletId, array $entries, int $initialBalance, ?string $initialPreviousHash): ChainVerificationResultDTO
    {
        if ($entries === []) {
            return new ChainVerificationResultDTO(ChainVerificationStatus::VALID, null, $initialBalance, $initialPreviousHash);
        }

        $hashes = '';
        foreach ($entries as $entry) {
            $hashes .= self::decodeHash($entry->entryHash) ?? self::GENESIS_HASH;
        }
        $previous = self::decodeHash($initialPreviousHash);

        return $this->ffi === null
            ? $this->verifyInPhp($walletId, $entries, $hashes, $initialBalance, $previous ?? self::GENESIS_HASH)
            : $this->verifyNative($this->ffi, $walletId, $entries, $hashes, $initialBalance, $previous);
    }

    /**
     * @param  list<LedgerChainEntryDTO>  $entries
     */
    private function verifyNative(FFI $ffi, int $walletId, array $entries, string $hashes, int $initialBalance, ?string $previous): ChainVerificationResultDTO
    {
        // Vetores empacotados em C (ordem de bytes nativa), sem laço por elemento no PHP.
        $amounts = pack('Q*', ...array_map(static fn (LedgerChainEntryDTO $e): int => $e->amountCents, $entries));
        $balances = pack('q*', ...array_map(static fn (LedgerChainEntryDTO $e): int => $e->balanceAfterCents, $entries));
        $types = pack('C*', ...array_map(static fn (LedgerChainEntryDTO $e): int => self::typeByte($e->type), $entries));

        $finalBalance = self::allocate($ffi, 'int64_t[1]');
        $failedIndex = self::allocate($ffi, 'size_t[1]');
        $lastHash = self::allocate($ffi, 'uint8_t[32]');

        $code = $ffi->verify_ledger_batch(
            $walletId, count($entries), $amounts, $types, $balances, $hashes,
            $this->secretKey, strlen($this->secretKey), $initialBalance, $previous,
            $finalBalance, $lastHash, $failedIndex,
        );

        $status = match ($code) {
            self::LE_OK => ChainVerificationStatus::VALID,
            self::LE_BALANCE_MISMATCH, self::LE_ERR_OVERFLOW => ChainVerificationStatus::BALANCE_MISMATCH,
            self::LE_HASH_MISMATCH => ChainVerificationStatus::HASH_MISMATCH,
            default => throw new RuntimeException("ledger_engine.verify_ledger_batch falhou (código {$code})."),
        };

        $last = FFI::string($lastHash, 32);

        return new ChainVerificationResultDTO(
            $status,
            $status === ChainVerificationStatus::VALID ? null : self::scalar($failedIndex, 'Q'),
            self::scalar($finalBalance, 'q'),
            $last === self::GENESIS_HASH ? null : bin2hex($last),
        );
    }

    /**
     * Mesma semântica de verify_batch() em rust/ledger_engine/src/lib.rs.
     *
     * @param  list<LedgerChainEntryDTO>  $entries
     */
    private function verifyInPhp(int $walletId, array $entries, string $hashes, int $initialBalance, string $previous): ChainVerificationResultDTO
    {
        $balance = $initialBalance;

        foreach ($entries as $index => $entry) {
            $fail = fn (ChainVerificationStatus $status): ChainVerificationResultDTO => new ChainVerificationResultDTO(
                $status, $index, $balance, $previous === self::GENESIS_HASH ? null : bin2hex($previous),
            );

            // Overflow de int64 em PHP viraria float; o Rust o trata como saldo inválido.
            $overflow = $entry->amountCents < 0 || ($entry->type === EntryType::CREDIT
                ? $balance > PHP_INT_MAX - $entry->amountCents
                : $balance < PHP_INT_MIN + $entry->amountCents);
            if ($overflow) {
                return $fail(ChainVerificationStatus::BALANCE_MISMATCH);
            }

            $expected = $entry->type === EntryType::CREDIT
                ? $balance + $entry->amountCents
                : $balance - $entry->amountCents;

            if ($expected !== $entry->balanceAfterCents) {
                return $fail(ChainVerificationStatus::BALANCE_MISMATCH);
            }

            $stored = substr($hashes, $index * 32, 32);
            $computed = $this->hmac($walletId, $entry->type, $entry->amountCents, $entry->balanceAfterCents, $previous);

            if (! hash_equals($computed, $stored)) {
                return $fail(ChainVerificationStatus::HASH_MISMATCH);
            }

            $balance = $expected;
            $previous = $stored;
        }

        return new ChainVerificationResultDTO(ChainVerificationStatus::VALID, null, $balance, bin2hex($previous));
    }

    /**
     * Mensagem canônica de 65 bytes idêntica a canonical_message() do crate Rust.
     */
    private function hmac(int $walletId, EntryType $type, int $amountCents, int $balanceAfterCents, string $previous): string
    {
        $message = self::DOMAIN_TAG
            .pack('J', $walletId)
            .pack('C', self::typeByte($type))
            .pack('J', $amountCents)
            .pack('J', $balanceAfterCents)
            .$previous;

        return hash_hmac('sha256', $message, $this->secretKey, true);
    }

    private function assertKey(): void
    {
        if ($this->secretKey === '') {
            throw new LogicException('LEDGER_HMAC_KEY não configurada: lançamentos não podem ser assinados nem verificados.');
        }
    }

    private static function typeByte(EntryType $type): int
    {
        return match ($type) {
            EntryType::CREDIT => 1,
            EntryType::DEBIT => 2,
        };
    }

    /**
     * @return string|null 32 bytes binários
     */
    private static function decodeHash(?string $hex): ?string
    {
        if ($hex === null) {
            return null;
        }

        $binary = strlen($hex) === 64 && ctype_xdigit($hex) ? hex2bin($hex) : false;
        if ($binary === false) {
            throw new InvalidArgumentException('Hash do ledger deve ter 64 caracteres hexadecimais.');
        }

        return $binary;
    }

    /**
     * Lê um inteiro de 64 bits de um CData de 1 elemento (q = int64_t, Q = size_t), na ordem nativa.
     */
    private static function scalar(CData $value, string $format): int
    {
        $decoded = unpack($format, FFI::string($value, 8));
        $scalar = $decoded === false ? null : ($decoded[1] ?? null);

        return is_int($scalar) ? $scalar : throw new RuntimeException('FFI devolveu um valor inválido.');
    }

    private static function allocate(FFI $ffi, string $type): CData
    {
        return $ffi->new($type) ?? throw new RuntimeException("FFI não alocou {$type}.");
    }

    private static function load(?string $libraryPath): ?FFI
    {
        if ($libraryPath === null || ! extension_loaded('ffi') || ! is_file($libraryPath)) {
            return null;
        }

        try {
            $ffi = FFI::cdef(self::CDEF, $libraryPath);

            return $ffi->ledger_engine_abi_version() === self::ABI_VERSION ? $ffi : null;
        } catch (Throwable) {
            return null; // FFI desabilitado neste SAPI ou biblioteca inválida: usa o fallback em PHP.
        }
    }
}
