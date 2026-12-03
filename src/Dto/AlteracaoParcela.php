<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Enum\MetodoPagamento;
use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Alteração de parcela (PATCH .../parcelas/{id}). Sempre com a `versao` atual (leia a parcela antes).
 *
 * Dois tipos, que a API não deixa misturar (visto na conta de desenvolvimento em 2026-12-03: 400 "Não
 * é possível alterar a perda e outros campos da parcela na mesma requisição"):
 * - alteração comum: `valor_bruto` obrigatório (mesmo quando só o vencimento muda) e os campos que mudam;
 * - perda ({@see perda()}): só `versao` + `perda`. A parcela fica PERDIDO e sai do "a receber". É o
 *   caminho para um lançamento cancelado do nosso lado, já que a API não tem DELETE de lançamento.
 */
final class AlteracaoParcela
{
    public readonly ?int $centavos;
    public readonly ?int $perdaCentavos;

    public function __construct(
        public readonly int $versao,
        ?string $valorBruto,
        public readonly ?\DateTimeInterface $vencimento = null,
        public readonly ?string $descricao = null,
        public readonly ?string $nota = null,
        public readonly ?MetodoPagamento $metodoPagamento = null,
        public readonly ?string $contaFinanceiraId = null,
        public readonly ?\DateTimeInterface $perdaEm = null,
        ?string $perdaValor = null,
    ) {
        if (($perdaEm === null) !== ($perdaValor === null)) {
            throw new \InvalidArgumentException('Perda precisa de data e valor.');
        }
        $this->perdaCentavos = $perdaValor === null ? null : Valor::centavos($perdaValor, 'Valor da perda', permitirZero: false);

        if ($perdaEm !== null) {
            if ($valorBruto !== null || $vencimento !== null || $descricao !== null || $nota !== null || $metodoPagamento !== null || $contaFinanceiraId !== null) {
                throw new \InvalidArgumentException('A perda vai sozinha: a API recusa perda junto com outros campos da parcela. Use AlteracaoParcela::perda().');
            }
            $this->centavos = null;

            return;
        }
        if ($valorBruto === null) {
            throw new \InvalidArgumentException('Alteração de parcela exige o valor bruto (mesmo quando só o vencimento muda).');
        }
        $this->centavos = Valor::centavos($valorBruto, 'Valor da parcela');
    }

    /** Mantém o valor e a versão da parcela lida, troca só o vencimento. */
    public static function novoVencimento(Parcela $parcela, \DateTimeInterface $vencimento): self
    {
        return new self($parcela->versao, $parcela->valorBruto ?? '0', $vencimento);
    }

    /** Marca `$valor` da parcela como perdido em `$data` (sozinho, como a API exige). */
    public static function perda(int $versao, \DateTimeInterface $data, string $valor): self
    {
        return new self($versao, null, perdaEm: $data, perdaValor: $valor);
    }

    public function isPerda(): bool
    {
        return $this->perdaEm !== null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->perdaEm !== null && $this->perdaCentavos !== null) {
            return ['versao' => $this->versao, 'perda' => ['data' => $this->perdaEm->format('Y-m-d'), 'valor' => Valor::paraApi($this->perdaCentavos)]];
        }

        $corpo = [
            'versao' => $this->versao,
            'composicao_valor' => ['valor_bruto' => Valor::paraApi((int) $this->centavos)],
        ];
        if ($this->vencimento !== null) {
            $corpo['vencimento'] = $this->vencimento->format('Y-m-d');
        }
        if ($this->descricao !== null) {
            $corpo['descricao'] = $this->descricao;
        }
        if ($this->nota !== null) {
            $corpo['nota'] = $this->nota;
        }
        if ($this->metodoPagamento !== null) {
            $corpo['metodo_pagamento'] = $this->metodoPagamento->value;
        }
        if ($this->contaFinanceiraId !== null) {
            $corpo['id_conta_financeira'] = $this->contaFinanceiraId;
        }

        return $corpo;
    }
}
