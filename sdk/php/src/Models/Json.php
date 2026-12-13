<?php

declare(strict_types=1);

namespace FastLaravel\LedgerSdk\Models;

use FastLaravel\LedgerSdk\Exceptions\UnexpectedResponseException;

/**
 * Leitura tipada do JSON de resposta: campo ausente ou de outro tipo vira UnexpectedResponseException.
 */
final readonly class Json
{
    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    public static function object(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (! is_array($value)) {
            throw self::invalid($key, 'objeto');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function list(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        if (! is_array($value) || ! array_is_list($value)) {
            throw self::invalid($key, 'lista');
        }

        $items = [];
        foreach ($value as $item) {
            if (! is_array($item)) {
                throw self::invalid($key, 'lista de objetos');
            }
            /** @var array<string, mixed> $item */
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function string(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (! is_string($value)) {
            throw self::invalid($key, 'string');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function nullableString(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw self::invalid($key, 'string ou null');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function int(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        if (! is_int($value)) {
            throw self::invalid($key, 'inteiro');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function nullableInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;
        if ($value !== null && ! is_int($value)) {
            throw self::invalid($key, 'inteiro ou null');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function bool(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        if (! is_bool($value)) {
            throw self::invalid($key, 'booleano');
        }

        return $value;
    }

    private static function invalid(string $key, string $type): UnexpectedResponseException
    {
        return new UnexpectedResponseException("Campo \"{$key}\" ausente ou não é {$type}.", 0);
    }
}
