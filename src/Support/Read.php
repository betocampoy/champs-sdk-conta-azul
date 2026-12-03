<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Support;

/** Leitura tolerante das respostas: campo ausente ou de tipo inesperado vira null. */
final class Read
{
    private function __construct() {}

    public static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }

    public static function int(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }

    public static function bool(array $data, string $key): ?bool
    {
        $value = $data[$key] ?? null;

        return is_bool($value) ? $value : null;
    }

    /** Dinheiro em string com 2 casas ("99.90"), para comparar sem erro de arredondamento. */
    public static function decimal(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_numeric($value) ? number_format((float) $value, 2, '.', '') : null;
    }

    /** @return array<mixed> */
    public static function array(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /** @return list<array<mixed>> só os itens que são objetos */
    public static function lista(array $data, string ...$keys): array
    {
        foreach ($keys as $key) {
            if (is_array($data[$key] ?? null)) {
                return array_values(array_filter($data[$key], 'is_array'));
            }
        }

        return [];
    }

    /** Data "Y-m-d" (aceita data-hora ISO, usa só a parte da data). */
    public static function date(array $data, string $key): ?\DateTimeImmutable
    {
        $value = self::string($data, $key);
        if ($value === null || strlen($value) < 10) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date === false ? null : $date;
    }
}
