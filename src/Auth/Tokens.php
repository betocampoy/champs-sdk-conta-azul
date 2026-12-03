<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Auth;

/**
 * Os tokens de UMA conexão. O access token vale 1 hora (`expires_in`). O refresh token vale até
 * 2 anos ou até a próxima renovação, o que vier antes: a resposta não informa a validade dele, por
 * isso não há `refreshExpiresAt` aqui.
 *
 * Use {@see toArray()}/{@see fromArray()} para persistir (cifrado: é segredo).
 */
final class Tokens
{
    /** Folga para não usar um token que expira durante a própria requisição. */
    private const MARGEM_SEGUNDOS = 60;

    public function __construct(
        #[\SensitiveParameter]
        public readonly string $accessToken,
        #[\SensitiveParameter]
        public readonly string $refreshToken,
        public readonly int $expiresAt,
        public readonly int $obtidoEm,
    ) {}

    /** @param array<mixed> $data resposta do POST /oauth/token */
    public static function fromResponse(array $data, int $now): self
    {
        return new self(
            (string) $data['access_token'],
            (string) ($data['refresh_token'] ?? ''),
            $now + (int) ($data['expires_in'] ?? 3600),
            $now,
        );
    }

    /** @param array{accessToken:string, refreshToken:string, expiresAt:int, obtidoEm?:int} $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['accessToken'],
            (string) $data['refreshToken'],
            (int) $data['expiresAt'],
            (int) ($data['obtidoEm'] ?? 0),
        );
    }

    /** @return array{accessToken:string, refreshToken:string, expiresAt:int, obtidoEm:int} */
    public function toArray(): array
    {
        return [
            'accessToken' => $this->accessToken,
            'refreshToken' => $this->refreshToken,
            'expiresAt' => $this->expiresAt,
            'obtidoEm' => $this->obtidoEm,
        ];
    }

    public function isValid(int $now): bool
    {
        return $this->accessToken !== '' && $this->expiresAt - self::MARGEM_SEGUNDOS > $now;
    }

    public function canRefresh(): bool
    {
        return $this->refreshToken !== '';
    }

    public function __debugInfo(): array
    {
        return [
            'accessToken' => '***',
            'refreshToken' => '***',
            'expiresAt' => $this->expiresAt,
            'obtidoEm' => $this->obtidoEm,
        ];
    }
}
