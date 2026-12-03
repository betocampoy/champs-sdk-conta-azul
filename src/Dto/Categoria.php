<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/** Categoria financeira (plano de contas). `tipo`: RECEITA ou DESPESA. */
final class Categoria
{
    public function __construct(
        public readonly string $id,
        public readonly string $nome,
        public readonly ?string $tipo,
        public readonly ?string $categoriaPai,
        public readonly ?string $entradaDre,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $pai = $data['categoria_pai'] ?? null;

        return new self(
            (string) Read::string($data, 'id'),
            (string) Read::string($data, 'nome'),
            Read::string($data, 'tipo'),
            is_array($pai) ? Read::string($pai, 'id') : Read::string($data, 'categoria_pai'),
            Read::string($data, 'entrada_dre'),
        );
    }
}
