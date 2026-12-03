<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Http;

use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ApiException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\AuthenticationException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\NotFoundException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\RateLimitException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ValidationException;

/**
 * Traduz a resposta de erro do Conta Azul para a exceção do SDK.
 *
 * Formatos vistos na documentação (2026-12): `{"error": "<mensagem>"}` em /v1/financeiro,
 * /v1/categorias, /v1/centro-de-custo e /v1/conta-financeira desde 19/10/2026; antes
 * `{"code", "message"}`. 429: `{"error": "too_many_requests", "error_description": "..."}` com o
 * header `Retry-After`. O OAuth usa `error`, `error_subtype` e `error_description`.
 */
final class ResponseErrors
{
    /** @param array{status:int, headers?:array<string,string|array>, body:string} $response */
    public static function throwIfError(array $response): void
    {
        $status = $response['status'];
        if ($status < 400) {
            return;
        }

        $message = sprintf('Conta Azul respondeu %d: %s', $status, self::message($response['body']));

        throw match ($status) {
            400, 422 => new ValidationException($message, $status, $response['body']),
            401 => new AuthenticationException($message, $status, $response['body']),
            404 => new NotFoundException($message, $status, $response['body']),
            429 => new RateLimitException($message, $status, $response['body'], self::retryAfter($response['headers'] ?? [])),
            default => new ApiException($message, $status, $response['body']),
        };
    }

    /**
     * @param array{status:int, body:string} $response
     * @return array<mixed>
     */
    public static function decode(array $response): array
    {
        if (trim($response['body']) === '') {
            return [];
        }

        $data = json_decode($response['body'], true);
        if (!is_array($data)) {
            throw new ApiException('Conta Azul devolveu uma resposta que não é JSON.', $response['status'], mb_substr($response['body'], 0, 500));
        }

        return $data;
    }

    /** @return array<mixed> o corpo de erro decodificado, ou [] se não for JSON */
    public static function errorData(string $body): array
    {
        $data = json_decode($body, true);

        return is_array($data) ? $data : [];
    }

    private static function message(string $body): string
    {
        $data = self::errorData($body);
        if ($data === []) {
            return trim($body) === '' ? 'sem detalhe' : mb_substr($body, 0, 500);
        }

        $partes = [];
        foreach (['error', 'message', 'error_description', 'mensagem', 'detail'] as $key) {
            if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '' && !in_array($data[$key], $partes, true)) {
                $partes[] = $data[$key];
            }
        }

        return $partes === [] ? mb_substr($body, 0, 500) : implode(' - ', $partes);
    }

    /** @param array<string, string|array> $headers */
    private static function retryAfter(array $headers): ?int
    {
        foreach ($headers as $nome => $valor) {
            if (strtolower((string) $nome) !== 'retry-after') {
                continue;
            }
            $valor = is_array($valor) ? ($valor[0] ?? null) : $valor;
            if (is_numeric($valor)) {
                return max(0, (int) $valor);
            }
            // Formato de data HTTP (RFC 9110).
            $quando = is_string($valor) ? strtotime($valor) : false;

            return $quando === false ? null : max(0, $quando - time());
        }

        return null;
    }
}
