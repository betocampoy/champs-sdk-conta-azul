<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/**
 * Conta financeira (banco, caixa, cartão...). `tipo` fica em texto: a lista do Conta Azul cresce
 * (CONTA_CORRENTE, CAIXINHA, APLICACAO, CARTAO_CREDITO, INVESTIMENTO, OUTROS, MEIOS_RECEBIMENTO,
 * POUPANCA, COBRANCAS_CONTA_AZUL, RECEBA_FACIL_CARTAO).
 */
final class ContaFinanceira
{
    public function __construct(
        public readonly string $id,
        public readonly string $nome,
        public readonly ?string $tipo,
        public readonly ?string $banco,
        public readonly ?string $agencia,
        public readonly ?string $numero,
        public readonly bool $ativo,
        public readonly bool $padrao,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) Read::string($data, 'id'),
            (string) Read::string($data, 'nome'),
            Read::string($data, 'tipo'),
            Read::string($data, 'banco'),
            Read::string($data, 'agencia'),
            Read::string($data, 'numero'),
            Read::bool($data, 'ativo') ?? true,
            Read::bool($data, 'conta_padrao') ?? false,
        );
    }

    /** A Receba Fácil não é aceita em contas a pagar. */
    public function aceitaContaAPagar(): bool
    {
        return $this->tipo !== 'RECEBA_FACIL_CARTAO';
    }
}
