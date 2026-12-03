<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

final class ParcelaCriada
{
    public function __construct(
        public readonly string $id,
        public readonly ?int $versao,
        public readonly ?int $indice,
        public readonly ?string $status,
        public readonly ?\DateTimeImmutable $vencimento,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) Read::string($data, 'id'),
            Read::int($data, 'versao'),
            Read::int($data, 'indice'),
            Read::string($data, 'status'),
            Read::date($data, 'data_vencimento'),
        );
    }
}
