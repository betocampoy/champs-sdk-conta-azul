<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/**
 * A conexão não tem mais como renovar o token: o acesso foi revogado no Conta Azul
 * (`access_revoked`), o refresh token não vale mais (`invalid_refresh_token`, ex. outro processo
 * já o usou) ou a conexão nunca foi autorizada. Só volta com o usuário refazendo a autorização.
 */
class ReautorizacaoNecessariaException extends ContaAzulException
{
    public function __construct(
        string $message,
        private readonly ?string $motivo = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** O `error_subtype` do Conta Azul (`access_revoked`, `invalid_refresh_token`) ou null. */
    public function getMotivo(): ?string
    {
        return $this->motivo;
    }
}
