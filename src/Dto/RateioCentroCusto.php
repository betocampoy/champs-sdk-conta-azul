<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/** Parte do valor de uma categoria atribuída a um centro de custo. */
final class RateioCentroCusto
{
    public readonly int $centavos;

    public function __construct(
        public readonly string $centroCustoId,
        string $valor,
    ) {
        if ($centroCustoId === '') {
            throw new \InvalidArgumentException('Centro de custo sem id.');
        }
        $this->centavos = Valor::centavos($valor, 'Valor do centro de custo', permitirZero: false);
    }

    public function valor(): string
    {
        return Valor::decimal($this->centavos);
    }

    /** @return array{id_centro_custo:string, valor:float} */
    public function toArray(): array
    {
        return ['id_centro_custo' => $this->centroCustoId, 'valor' => Valor::paraApi($this->centavos)];
    }
}
