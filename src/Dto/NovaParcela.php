<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Enum\MetodoPagamento;
use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Uma parcela do lançamento. A parcela nasce EM ABERTO: a API não aceita criar já paga. Para
 * quitar, chame `baixar()` com o id da parcela devolvido na criação.
 */
final class NovaParcela
{
    public readonly int $centavos;

    public function __construct(
        public readonly string $descricao,
        public readonly \DateTimeInterface $vencimento,
        public readonly string $contaFinanceiraId,
        string $valorBruto,
        public readonly ?MetodoPagamento $metodoPagamento = null,
        public readonly ?string $nota = null,
    ) {
        if ($contaFinanceiraId === '') {
            throw new \InvalidArgumentException('A parcela precisa da conta financeira.');
        }
        if (trim($descricao) === '') {
            throw new \InvalidArgumentException('A parcela precisa de descrição.');
        }
        $this->centavos = Valor::centavos($valorBruto, 'Valor da parcela', permitirZero: false);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $corpo = [
            'descricao' => mb_substr(trim($this->descricao), 0, 255),
            'data_vencimento' => $this->vencimento->format('Y-m-d'),
            'conta_financeira' => $this->contaFinanceiraId,
            'detalhe_valor' => ['valor_bruto' => Valor::paraApi($this->centavos)],
        ];
        if ($this->metodoPagamento !== null) {
            $corpo['metodo_pagamento'] = $this->metodoPagamento->value;
        }
        if ($this->nota !== null && $this->nota !== '') {
            $corpo['nota'] = $this->nota;
        }

        return $corpo;
    }
}
