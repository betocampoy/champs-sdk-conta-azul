<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/**
 * A empresa dona da conexão (GET /v1/pessoas/conta-conectada). Guarde o `idEmpresa`: identifica a
 * empresa (duas conexões com o mesmo id são a mesma empresa) e é o que a revogação pede.
 */
final class ContaConectada
{
    public function __construct(
        public readonly string $idEmpresa,
        public readonly ?string $razaoSocial,
        public readonly ?string $nomeFantasia,
        public readonly ?string $documento,
        public readonly ?string $email,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) Read::string($data, 'id_empresa'),
            Read::string($data, 'razao_social'),
            Read::string($data, 'nome_fantasia'),
            Read::string($data, 'documento'),
            Read::string($data, 'email'),
        );
    }

    public function nome(): string
    {
        return $this->nomeFantasia ?: ($this->razaoSocial ?: $this->idEmpresa);
    }
}
