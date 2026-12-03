<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Enum\MetodoPagamento;
use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Quitação (total ou parcial) de uma parcela (POST .../parcelas/{id}/baixa).
 *
 * `valorBruto` é o valor da parcela que está sendo quitado, SEM juros e multa, que vão separados
 * (confirmado na conta de desenvolvimento em 2026-12-03: parcela de 2,00 baixada com valor_bruto 2,00
 * + juros 0,30 + multa 0,04 ficou QUITADO, com total recebido 2,34 na busca).
 *
 * `nsu` é o único campo livre de referência da baixa (ex.: o nosso número do boleto, o endToEndId
 * do Pix).
 */
final class NovaBaixa
{
    public readonly int $centavos;
    public readonly int $jurosCentavos;
    public readonly int $multaCentavos;
    public readonly int $descontoCentavos;
    public readonly int $taxaCentavos;

    public function __construct(
        public readonly \DateTimeInterface $dataPagamento,
        public readonly string $contaFinanceiraId,
        string $valorBruto,
        public readonly ?MetodoPagamento $metodoPagamento = null,
        string $juros = '0',
        string $multa = '0',
        string $desconto = '0',
        string $taxa = '0',
        public readonly ?string $observacao = null,
        public readonly ?string $nsu = null,
    ) {
        if ($contaFinanceiraId === '') {
            throw new \InvalidArgumentException('A baixa precisa da conta financeira em que o dinheiro entrou/saiu.');
        }
        $this->centavos = Valor::centavos($valorBruto, 'Valor da baixa');
        $this->jurosCentavos = Valor::centavos($juros, 'Juros');
        $this->multaCentavos = Valor::centavos($multa, 'Multa');
        $this->descontoCentavos = Valor::centavos($desconto, 'Desconto');
        $this->taxaCentavos = Valor::centavos($taxa, 'Taxa');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $composicao = ['valor_bruto' => Valor::paraApi($this->centavos)];
        foreach (['juros' => $this->jurosCentavos, 'multa' => $this->multaCentavos, 'desconto' => $this->descontoCentavos, 'taxa' => $this->taxaCentavos] as $campo => $centavos) {
            if ($centavos > 0) {
                $composicao[$campo] = Valor::paraApi($centavos);
            }
        }

        $corpo = [
            'data_pagamento' => $this->dataPagamento->format('Y-m-d'),
            'composicao_valor' => $composicao,
            'conta_financeira' => $this->contaFinanceiraId,
        ];
        if ($this->metodoPagamento !== null) {
            $corpo['metodo_pagamento'] = $this->metodoPagamento->value;
        }
        if ($this->observacao !== null && $this->observacao !== '') {
            $corpo['observacao'] = $this->observacao;
        }
        if ($this->nsu !== null && $this->nsu !== '') {
            $corpo['nsu'] = $this->nsu;
        }

        return $corpo;
    }
}
