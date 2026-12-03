<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoPerfil;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoPessoa;

/** Corpo do POST /v1/pessoas, só com o que um lançamento financeiro precisa. */
final class NovaPessoa
{
    /** @param list<TipoPerfil> $perfis */
    public function __construct(
        public readonly string $nome,
        public readonly TipoPessoa $tipo,
        public readonly array $perfis,
        public readonly ?string $documento = null,
        public readonly ?string $email = null,
        public readonly ?string $observacao = null,
    ) {
        if (trim($nome) === '') {
            throw new \InvalidArgumentException('Nome da pessoa é obrigatório.');
        }
        if ($perfis === []) {
            throw new \InvalidArgumentException('Informe ao menos um perfil (cliente, fornecedor...).');
        }
    }

    /** Pessoa por CPF/CNPJ: o tipo sai do tamanho do documento. */
    public static function comDocumento(string $nome, string $documento, TipoPerfil ...$perfis): self
    {
        return new self($nome, TipoPessoa::doDocumento($documento), array_values($perfis), $documento);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $corpo = [
            'nome' => mb_substr(trim($this->nome), 0, 255),
            'tipo_pessoa' => $this->tipo->value,
            'perfis' => array_map(static fn (TipoPerfil $p) => ['tipo_perfil' => $p->value], $this->perfis),
        ];
        $digitos = $this->documento === null ? '' : (string) preg_replace('/\D/', '', $this->documento);
        if ($digitos !== '') {
            $corpo[strlen($digitos) === 11 ? 'cpf' : 'cnpj'] = $digitos;
        }
        if ($this->email !== null && $this->email !== '') {
            $corpo['email'] = $this->email;
        }
        if ($this->observacao !== null && $this->observacao !== '') {
            $corpo['observacao'] = $this->observacao;
        }

        return $corpo;
    }
}
