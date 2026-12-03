<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/**
 * Resposta 201 da criação (síncrona desde 10/2026; o retorno por protocolo foi descontinuado).
 * Guarde `id` e o id de cada parcela: a baixa e a correção são por parcela.
 */
final class LancamentoCriado
{
    /** @param list<ParcelaCriada> $parcelas */
    public function __construct(
        public readonly string $id,
        public readonly ?int $versao,
        public readonly ?string $referenciaExterna,
        public readonly array $parcelas,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $parcelas = array_map(
            static fn (array $p) => ParcelaCriada::fromArray($p),
            Read::lista(Read::array($data, 'condicao_pagamento'), 'parcelas'),
        );

        return new self(
            (string) Read::string($data, 'id'),
            Read::int($data, 'versao'),
            Read::string($data, 'referencia_externa'),
            $parcelas,
        );
    }

    /** A primeira parcela (lançamento à vista tem só ela). */
    public function parcela(): ParcelaCriada
    {
        return $this->parcelas[0] ?? throw new \LogicException('O Conta Azul não devolveu parcelas para o lançamento ' . $this->id . '.');
    }
}
