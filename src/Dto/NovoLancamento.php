<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Enum\MetodoPagamento;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Conta a receber ou a pagar (POST /v1/financeiro/contas-a-receber | contas-a-pagar).
 *
 * O valor do lançamento é a soma do rateio (a API exige que sejam iguais). As parcelas também
 * precisam somar esse valor: a documentação não diz isso, mas um lançamento cujas parcelas não
 * fecham com o total não tem sentido, então o SDK recusa antes de chamar.
 *
 * `referenciaExterna`: o id do lançamento NO SEU SISTEMA. A API grava e devolve na leitura da
 * parcela (`Parcela::$codigoReferencia`), mas NÃO impede duplicata (a mesma referência foi aceita
 * duas vezes na conta de desenvolvimento, 2026-12-03) nem filtra por ela: quem garante que o mesmo
 * lançamento não vai duas vezes é a aplicação. Ela aparece para o usuário do Conta Azul.
 */
final class NovoLancamento
{
    public readonly int $centavos;

    /**
     * @param list<Rateio>      $rateio
     * @param list<NovaParcela> $parcelas
     */
    public function __construct(
        public readonly TipoLancamento $tipo,
        public readonly string $descricao,
        public readonly \DateTimeInterface $competencia,
        public readonly string $contaFinanceiraId,
        public readonly string $pessoaId,
        public readonly array $rateio,
        public readonly array $parcelas,
        public readonly ?string $observacao = null,
        public readonly ?string $referenciaExterna = null,
    ) {
        if (trim($descricao) === '') {
            throw new \InvalidArgumentException('O lançamento precisa de descrição.');
        }
        if ($contaFinanceiraId === '' || $pessoaId === '') {
            throw new \InvalidArgumentException('O lançamento precisa da conta financeira e do cliente/fornecedor.');
        }
        if ($rateio === [] || $parcelas === []) {
            throw new \InvalidArgumentException('O lançamento precisa de ao menos uma categoria e uma parcela.');
        }
        $categorias = array_map(static fn (Rateio $r) => $r->categoriaId, $rateio);
        if (count($categorias) !== count(array_unique($categorias))) {
            throw new \InvalidArgumentException('Categoria repetida no rateio: junte com Rateio::agrupar().');
        }

        $this->centavos = array_sum(array_map(static fn (Rateio $r) => $r->centavos, $rateio));
        $somaParcelas = array_sum(array_map(static fn (NovaParcela $p) => $p->centavos, $parcelas));
        if ($somaParcelas !== $this->centavos) {
            throw new \InvalidArgumentException(sprintf('As parcelas (%s) não somam o valor do rateio (%s).', Valor::decimal($somaParcelas), Valor::decimal($this->centavos)));
        }
    }

    /**
     * O caso comum: uma parcela só, com o total, na mesma conta do lançamento.
     *
     * @param list<Rateio> $rateio categorias repetidas são agrupadas
     */
    public static function aVista(
        TipoLancamento $tipo,
        string $descricao,
        \DateTimeInterface $competencia,
        \DateTimeInterface $vencimento,
        string $contaFinanceiraId,
        string $pessoaId,
        array $rateio,
        ?MetodoPagamento $metodoPagamento = null,
        ?string $observacao = null,
        ?string $referenciaExterna = null,
        ?string $nota = null,
    ): self {
        $rateio = Rateio::agrupar($rateio);
        $total = Valor::decimal(array_sum(array_map(static fn (Rateio $r) => $r->centavos, $rateio)));

        return new self(
            $tipo,
            $descricao,
            $competencia,
            $contaFinanceiraId,
            $pessoaId,
            $rateio,
            [new NovaParcela($descricao, $vencimento, $contaFinanceiraId, $total, $metodoPagamento, $nota)],
            $observacao,
            $referenciaExterna,
        );
    }

    public function valor(): string
    {
        return Valor::decimal($this->centavos);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $corpo = [
            'descricao' => mb_substr(trim($this->descricao), 0, 255),
            'data_competencia' => $this->competencia->format('Y-m-d'),
            'valor' => Valor::paraApi($this->centavos),
            'conta_financeira' => $this->contaFinanceiraId,
            $this->tipo->campoPessoa() => $this->pessoaId,
            'rateio' => array_map(static fn (Rateio $r) => $r->toArray(), $this->rateio),
            'condicao_pagamento' => ['parcelas' => array_map(static fn (NovaParcela $p) => $p->toArray(), $this->parcelas)],
        ];
        if ($this->observacao !== null && $this->observacao !== '') {
            $corpo['observacao'] = $this->observacao;
        }
        if ($this->referenciaExterna !== null && $this->referenciaExterna !== '') {
            $corpo['referencia_externa'] = $this->referenciaExterna;
        }

        return $corpo;
    }
}
