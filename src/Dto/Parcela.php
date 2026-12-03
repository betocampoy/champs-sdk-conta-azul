<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/**
 * A parcela por id (GET .../eventos-financeiros/parcelas/{id}).
 *
 * `status`: PENDENTE (= em aberto), QUITADO (= recebido/pago), RECEBIDO_PARCIAL, ATRASADO,
 * CANCELADO, RENEGOCIADO, PERDIDO. `versao` é obrigatória para alterar a parcela
 * (AlteracaoParcela): sempre a mais recente.
 *
 * `codigoReferencia` (`evento.codigo_referencia`): é a `referencia_externa` enviada na criação
 * (confirmado na conta de desenvolvimento em 2026-12-03). Serve para conferir se um lançamento cuja
 * resposta se perdeu é mesmo o seu. Não é único: o Conta Azul aceita a mesma referência duas vezes.
 */
final class Parcela
{
    public const STATUS_PENDENTE = 'PENDENTE';
    public const STATUS_QUITADO = 'QUITADO';
    public const STATUS_PARCIAL = 'RECEBIDO_PARCIAL';
    public const STATUS_CANCELADO = 'CANCELADO';
    public const STATUS_PERDIDO = 'PERDIDO';

    /** @param list<Baixa> $baixas */
    public function __construct(
        public readonly string $id,
        public readonly int $versao,
        public readonly ?string $status,
        public readonly ?string $descricao,
        public readonly ?\DateTimeImmutable $vencimento,
        public readonly ?string $valorBruto,
        public readonly ?string $valorPago,
        public readonly ?string $naoPago,
        public readonly ?string $contaFinanceiraId,
        public readonly ?string $metodoPagamento,
        public readonly ?bool $conciliado,
        public readonly ?string $eventoId,
        public readonly ?string $eventoTipo,
        public readonly ?string $codigoReferencia,
        public readonly array $baixas,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $evento = Read::array($data, 'evento');
        $composicao = Read::array($data, 'valor_composicao') ?: Read::array($data, 'composicao_valor');
        $conta = Read::array($data, 'conta_financeira');

        return new self(
            (string) Read::string($data, 'id'),
            (int) Read::int($data, 'versao'),
            Read::string($data, 'status'),
            Read::string($data, 'descricao'),
            Read::date($data, 'data_vencimento'),
            Read::decimal($composicao, 'valor_bruto'),
            Read::decimal($data, 'valor_pago'),
            Read::decimal($data, 'nao_pago'),
            Read::string($data, 'id_conta_financeira') ?? Read::string($conta, 'id'),
            Read::string($data, 'metodo_pagamento'),
            Read::bool($data, 'conciliado'),
            Read::string($evento, 'id'),
            Read::string($evento, 'tipo'),
            Read::string($evento, 'codigo_referencia'),
            array_map(static fn (array $b) => Baixa::fromArray($b), Read::lista($data, 'baixas')),
        );
    }

    public function isQuitada(): bool
    {
        return in_array($this->status, [self::STATUS_QUITADO, 'RECEBIDO', 'PAGO'], true);
    }

    public function isEmAberto(): bool
    {
        return in_array($this->status, [self::STATUS_PENDENTE, 'EM_ABERTO', 'ATRASADO', self::STATUS_PARCIAL], true);
    }
}
