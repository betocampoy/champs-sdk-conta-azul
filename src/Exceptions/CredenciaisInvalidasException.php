<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/**
 * O Conta Azul recusou o `client_id`/`client_secret` do app (`invalid_client`). É configuração da
 * aplicação, não da conexão: vale para todas as empresas conectadas.
 */
class CredenciaisInvalidasException extends ContaAzulException
{
}
