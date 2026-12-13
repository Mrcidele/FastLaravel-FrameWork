<?php

declare(strict_types=1);

namespace App\Enums\Finance;

enum ChainVerificationStatus: string
{
    case VALID = 'valid';
    /** balance_after_cents não bate com o saldo anterior ± amount_cents. */
    case BALANCE_MISMATCH = 'balance_mismatch';
    /** O HMAC recalculado difere do gravado: lançamento alterado, removido, reordenado ou forjado. */
    case HASH_MISMATCH = 'hash_mismatch';
    /** Lançamento sem hash (anterior à cadeia ou inserido por fora do repositório). */
    case MISSING_HASH = 'missing_hash';
    /** O fim da cadeia não bate com wallets.last_entry_hash (ex.: lançamentos finais removidos). */
    case ANCHOR_MISMATCH = 'anchor_mismatch';

    /** key_version sem chave configurada em LEDGER_HMAC_KEYS. */
    case UNKNOWN_KEY_VERSION = 'unknown_key_version';

    /** key_version menor que a do lançamento anterior: rotação só avança (bloqueia uso de chave aposentada). */
    case KEY_VERSION_REGRESSION = 'key_version_regression';
}
