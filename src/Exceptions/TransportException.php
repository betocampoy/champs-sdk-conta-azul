<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/**
 * Não foi possível falar com o Conta Azul (rede, timeout, DNS, TLS). Num POST, o pedido pode ter
 * chegado lá: quem cria algo precisa conferir antes de repetir.
 */
class TransportException extends ContaAzulException
{
}
