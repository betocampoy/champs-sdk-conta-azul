<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

final class CentroCusto
{
    public function __construct(
        public readonly string $id,
        public readonly string $nome,
        public readonly ?string $codigo,
        public readonly bool $ativo,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) Read::string($data, 'id'),
            (string) Read::string($data, 'nome'),
            Read::string($data, 'codigo'),
            Read::bool($data, 'ativo') ?? true,
        );
    }
}
