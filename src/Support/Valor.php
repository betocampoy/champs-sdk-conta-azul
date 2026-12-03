<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Support;

/**
 * Dinheiro: entra decimal da aplicação ("99.90", string com ponto), é somado em centavos (int,
 * sem erro de ponto flutuante) e sai como número JSON com 2 casas, que é o que a API espera.
 */
final class Valor
{
    private function __construct() {}

    public static function centavos(float|int|string $valor, string $campo, bool $permitirZero = true): int
    {
        if (is_string($valor) && !preg_match('/^-?\d+(\.\d{1,2})?$/', trim($valor))) {
            throw new \InvalidArgumentException(sprintf('%s deve ser decimal com ponto e até 2 casas: "%s".', $campo, $valor));
        }
        $centavos = (int) round(((float) $valor) * 100);
        if ($centavos < 0 || (!$permitirZero && $centavos === 0)) {
            throw new \InvalidArgumentException(sprintf('%s deve ser %s.', $campo, $permitirZero ? 'zero ou positivo' : 'maior que zero'));
        }

        return $centavos;
    }

    public static function decimal(int $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }

    /** Número JSON para a API. */
    public static function paraApi(int $centavos): float
    {
        return round($centavos / 100, 2);
    }
}
