<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Exceptions;

/** O Conta Azul respondeu com erro (4xx/5xx) ou com uma resposta inesperada. */
class ApiException extends ContaAzulException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus,
        private readonly string $responseBody = '',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getResponseBody(): string
    {
        return $this->responseBody;
    }

    /** 5xx: o pedido pode ter sido processado ou não. Quem cria algo precisa conferir antes de repetir. */
    public function isErroDoServidor(): bool
    {
        return $this->httpStatus >= 500;
    }
}
