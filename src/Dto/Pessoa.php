<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/** Cliente/fornecedor como a listagem (GET /v1/pessoas) ou a criação devolvem. */
final class Pessoa
{
    /** @param list<string> $perfis */
    public function __construct(
        public readonly string $id,
        public readonly string $nome,
        public readonly ?string $documento,
        public readonly array $perfis,
        public readonly bool $ativo,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $perfis = [];
        foreach (Read::array($data, 'perfis') as $perfil) {
            $valor = is_array($perfil) ? Read::string($perfil, 'tipo_perfil') : (is_string($perfil) ? $perfil : null);
            if ($valor !== null) {
                $perfis[] = $valor;
            }
        }
        $documento = Read::string($data, 'documento') ?? Read::string($data, 'cnpj') ?? Read::string($data, 'cpf');

        return new self(
            (string) Read::string($data, 'id'),
            (string) Read::string($data, 'nome'),
            $documento === null ? null : (string) preg_replace('/\D/', '', $documento),
            $perfis,
            Read::bool($data, 'ativo') ?? true,
        );
    }
}
