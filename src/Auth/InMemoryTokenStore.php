<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Auth;

use BetoCampoy\Champs\ContaAzulSdk\Contracts\TokenStoreInterface;

/**
 * Vale só para o processo atual: testes e comandos curtos. Num processo só não há concorrência,
 * então {@see atualizar()} não precisa de trava. Em produção, a aplicação implementa o store com
 * trava de linha no banco (ver TokenStoreInterface).
 */
final class InMemoryTokenStore implements TokenStoreInterface
{
    /** @var array<string, Tokens> */
    private array $tokens = [];

    /** Quantas vezes {@see atualizar()} gravou algo (os testes conferem que a renovação passou pela trava). */
    public int $atualizacoes = 0;

    public function get(string $conexao): ?Tokens
    {
        return $this->tokens[$conexao] ?? null;
    }

    public function atualizar(string $conexao, \Closure $operacao): Tokens
    {
        $novo = $operacao($this->tokens[$conexao] ?? null);
        $this->tokens[$conexao] = $novo;
        ++$this->atualizacoes;

        return $novo;
    }

    public function remover(string $conexao): void
    {
        unset($this->tokens[$conexao]);
    }

    /** Atalho de teste/comando: grava sem passar pela renovação. */
    public function salvar(string $conexao, Tokens $tokens): void
    {
        $this->tokens[$conexao] = $tokens;
    }
}
