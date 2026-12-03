<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/** Uma baixa registrada (resposta do POST da baixa, ou item de `baixas` da parcela). */
final class Baixa
{
    public function __construct(
        public readonly string $id,
        public readonly ?int $versao,
        public readonly ?\DateTimeImmutable $dataPagamento,
        public readonly ?string $valorBruto,
        public readonly ?string $metodoPagamento,
        public readonly ?string $nsu,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $composicao = Read::array($data, 'composicao_valor');

        return new self(
            (string) Read::string($data, 'id'),
            Read::int($data, 'versao'),
            Read::date($data, 'data_pagamento'),
            Read::decimal($composicao, 'valor_bruto'),
            Read::string($data, 'metodo_pagamento'),
            Read::string($data, 'nsu'),
        );
    }
}
