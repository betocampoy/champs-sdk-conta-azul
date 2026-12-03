<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/** Item da busca de contas a receber/pagar (.../contas-a-receber/buscar | contas-a-pagar/buscar). */
final class ParcelaResumo
{
    /**
     * @param list<string> $categorias   nomes
     * @param list<string> $centrosCusto nomes
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $descricao,
        public readonly ?\DateTimeImmutable $vencimento,
        public readonly ?\DateTimeImmutable $competencia,
        public readonly ?string $status,
        public readonly ?string $total,
        public readonly ?string $pago,
        public readonly ?string $naoPago,
        public readonly ?string $pessoaId,
        public readonly ?string $pessoaNome,
        public readonly array $categorias,
        public readonly array $centrosCusto,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $pessoa = Read::array($data, 'cliente') ?: Read::array($data, 'fornecedor');
        $nomes = static fn (array $itens) => array_values(array_filter(array_map(static fn (array $i) => Read::string($i, 'nome'), $itens)));

        return new self(
            (string) Read::string($data, 'id'),
            Read::string($data, 'descricao'),
            Read::date($data, 'data_vencimento'),
            Read::date($data, 'data_competencia'),
            Read::string($data, 'status_traduzido') ?? Read::string($data, 'status'),
            Read::decimal($data, 'total'),
            Read::decimal($data, 'pago'),
            Read::decimal($data, 'nao_pago'),
            Read::string($pessoa, 'id'),
            Read::string($pessoa, 'nome'),
            $nomes(Read::lista($data, 'categorias')),
            $nomes(Read::lista($data, 'centros_custo')),
        );
    }
}
