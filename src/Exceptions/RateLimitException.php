<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/**
 * HTTP 429: passou do limite (600 chamadas por minuto e 10 por segundo, por conta conectada).
 * O SDK não dorme: quem chama decide se espera {@see getRetryAfter()} segundos ou deixa para a
 * próxima execução da rotina.
 */
class RateLimitException extends ApiException
{
    public function __construct(
        string $message,
        int $httpStatus,
        string $responseBody = '',
        private readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $httpStatus, $responseBody);
    }

    /** Segundos indicados no header `Retry-After`; null se o Conta Azul não mandou. */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
