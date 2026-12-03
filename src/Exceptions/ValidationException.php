<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/**
 * HTTP 400: o Conta Azul recusou os dados (ex.: "Rateio diferente do valor do evento", "Categoria
 * inexistente", "Conta financeira inexistente"). Repetir igual não adianta.
 */
class ValidationException extends ApiException
{
}
