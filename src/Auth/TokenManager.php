<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Auth;

use BetoCampoy\Champs\ContaAzulSdk\Contracts\TokenStoreInterface;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ReautorizacaoNecessariaException;

/**
 * Entrega um access token válido para UMA conexão, renovando quando precisa.
 *
 * Toda renovação passa por TokenStoreInterface::atualizar() (exclusão mútua), e dentro dela o token
 * é relido: se outro processo acabou de renovar, usa o dele em vez de gastar o refresh token de
 * novo (o que derrubaria a conexão, porque o Conta Azul rotaciona o refresh token).
 *
 * Risco que o SDK não elimina: se a renovação chegar ao Conta Azul e a resposta se perder (queda de
 * rede no meio), o refresh token antigo já morreu e o novo nunca chegou. A conexão cai em
 * `ReautorizacaoNecessariaException` na próxima vez e o usuário autoriza de novo.
 */
final class TokenManager
{
    /** @var \Closure(): int */
    private readonly \Closure $now;

    /** @param (\Closure(): int)|null $now */
    public function __construct(
        private readonly ContaAzulOAuth $oauth,
        private readonly TokenStoreInterface $store,
        private readonly string $conexao,
        ?\Closure $now = null,
    ) {
        $this->now = $now ?? time(...);
    }

    /** @throws ReautorizacaoNecessariaException */
    public function accessToken(): string
    {
        $atual = $this->store->get($this->conexao);
        if ($atual !== null && $atual->isValid(($this->now)())) {
            return $atual->accessToken;
        }

        return $this->store->atualizar($this->conexao, function (?Tokens $relido): Tokens {
            if ($relido !== null && $relido->isValid(($this->now)())) {
                return $relido; // outro processo renovou enquanto esperávamos a trava
            }

            return $this->renovarDe($relido);
        })->accessToken;
    }

    /**
     * A API respondeu 401 com `$recusado`: renova, a menos que outro processo já tenha trocado o
     * token (aí basta usar o novo).
     *
     * @throws ReautorizacaoNecessariaException
     */
    public function renovarAposRecusa(string $recusado): string
    {
        return $this->store->atualizar($this->conexao, function (?Tokens $relido) use ($recusado): Tokens {
            if ($relido !== null && $relido->accessToken !== $recusado && $relido->isValid(($this->now)())) {
                return $relido;
            }

            return $this->renovarDe($relido);
        })->accessToken;
    }

    private function renovarDe(?Tokens $tokens): Tokens
    {
        if ($tokens === null || !$tokens->canRefresh()) {
            throw new ReautorizacaoNecessariaException('A conexão não está autorizada no Conta Azul.');
        }

        return $this->oauth->renovar($tokens->refreshToken);
    }
}
