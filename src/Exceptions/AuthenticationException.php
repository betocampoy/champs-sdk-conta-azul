<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/**
 * HTTP 401 numa chamada da API, mesmo depois de renovar o token uma vez. Normalmente quer dizer
 * que o acesso foi revogado no Conta Azul.
 */
class AuthenticationException extends ApiException
{
}
