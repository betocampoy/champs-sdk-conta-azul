<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Auth;

use BetoCampoy\Champs\ContaAzulSdk\Contracts\HttpClientAdapterInterface;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ApiException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\CredenciaisInvalidasException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ReautorizacaoNecessariaException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ValidationException;
use BetoCampoy\Champs\ContaAzulSdk\Http\ResponseErrors;
use BetoCampoy\Champs\ContaAzulSdk\Http\SymfonyHttpClientAdapter;

/**
 * Fluxo OAuth 2.0 (authorization code) do Conta Azul, para o APP (um `client_id` serve a todas as
 * empresas conectadas). Documentação: https://developers.contaazul.com/auth
 *
 * 1. {@see urlAutorizacao()}: manda o usuário para o Conta Azul, com um `state` guardado na sessão.
 * 2. No callback, confira o `state` e chame {@see trocarCodigo()} em até 3 minutos.
 * 3. Grave os tokens no seu TokenStoreInterface. Daí em diante quem renova é o TokenManager.
 *
 * Uma autorização por empresa do Conta Azul: cada uma gera os próprios tokens.
 */
final class ContaAzulOAuth
{
    public const AUTHORIZE_URL = 'https://login.contaazul.com/#/oauth/authorize';
    public const TOKEN_URL = 'https://api-v2.contaazul.com/oauth/token';
    public const CONNECTIONS_URL = 'https://api-v2.contaazul.com/oauth/connections/';
    public const ESCOPO = 'openid profile aws.cognito.signin.user.admin';

    private readonly HttpClientAdapterInterface $http;

    /** @var \Closure(): int */
    private readonly \Closure $now;

    /**
     * Credenciais vazias NÃO quebram a construção: num projeto Symfony o serviço é montado com
     * `%env(...)%`, e um ambiente sem Conta Azul configurado (teste, outra instalação) não pode
     * derrubar as telas que o injetam. A falta só é cobrada no uso ({@see isConfigurado()}).
     *
     * @param (\Closure(): int)|null $now relógio em segundos, trocável nos testes
     */
    public function __construct(
        public readonly string $clientId,
        #[\SensitiveParameter]
        private readonly string $clientSecret,
        public readonly string $redirectUri,
        ?HttpClientAdapterInterface $http = null,
        private readonly float $timeout = 30.0,
        ?\Closure $now = null,
    ) {
        $this->http = $http ?? new SymfonyHttpClientAdapter();
        $this->now = $now ?? time(...);
    }

    /** O app tem client_id, client_secret e redirect_uri? A tela usa para esconder o "Conectar". */
    public function isConfigurado(): bool
    {
        return trim($this->clientId) !== '' && trim($this->clientSecret) !== '' && trim($this->redirectUri) !== '';
    }

    /** @throws CredenciaisInvalidasException */
    private function exigirConfigurado(): void
    {
        if (!$this->isConfigurado()) {
            throw new CredenciaisInvalidasException('App do Conta Azul não configurado: informe client_id, client_secret e redirect_uri.');
        }
    }

    /** Valor aleatório para o `state` (proteção contra CSRF no callback). */
    public static function novoState(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * URL para onde mandar o usuário. O escopo vai com `+` (como na documentação), e o
     * `redirect_uri` precisa ser idêntico ao cadastrado no app.
     */
    public function urlAutorizacao(string $state): string
    {
        $this->exigirConfigurado();
        if ($state === '') {
            throw new \InvalidArgumentException('Informe o state (guarde-o na sessão e confira no callback).');
        }

        return self::AUTHORIZE_URL . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'state' => $state,
            'scope' => self::ESCOPO,
        ], '', '&', PHP_QUERY_RFC1738);
    }

    /** Troca o `code` do callback pelos tokens. O código vale 3 minutos e só pode ser usado uma vez. */
    public function trocarCodigo(#[\SensitiveParameter] string $code): Tokens
    {
        if ($code === '') {
            throw new \InvalidArgumentException('O code do callback veio vazio.');
        }

        return $this->token([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
        ]);
    }

    /**
     * Renova com o refresh token. Devolve um refresh token NOVO; o anterior deixa de valer na hora.
     * Chame só de dentro de TokenStoreInterface::atualizar() (o TokenManager já faz isso).
     *
     * @throws ReautorizacaoNecessariaException acesso revogado ou refresh token inválido
     * @throws CredenciaisInvalidasException    client_id/client_secret recusados
     */
    public function renovar(#[\SensitiveParameter] string $refreshToken): Tokens
    {
        if ($refreshToken === '') {
            throw new ReautorizacaoNecessariaException('A conexão não tem refresh token: autorize de novo no Conta Azul.');
        }

        return $this->token([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Desconecta a empresa: o refresh token morre na hora (o access token ainda vale até expirar).
     * Idempotente: já desconectada (204) ou sem conexão (404) contam como sucesso.
     *
     * @param string $idEmpresa o `id_empresa` de GET /v1/pessoas/conta-conectada
     */
    public function revogar(#[\SensitiveParameter] string $accessToken, string $idEmpresa): void
    {
        $response = $this->http->request('DELETE', self::CONNECTIONS_URL . rawurlencode($idEmpresa), [
            'headers' => ['Authorization' => 'Bearer ' . $accessToken],
            'timeout' => $this->timeout,
        ]);
        if ($response['status'] === 404) {
            return;
        }
        ResponseErrors::throwIfError($response);
    }

    /** @param array<string,string> $form */
    private function token(#[\SensitiveParameter] array $form): Tokens
    {
        $this->exigirConfigurado();
        $response = $this->http->request('POST', self::TOKEN_URL, [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($this->clientId . ':' . $this->clientSecret),
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            'form' => $form,
            'timeout' => $this->timeout,
        ]);

        if ($response['status'] >= 400) {
            $this->lancarErroDeToken($response);
        }

        $data = ResponseErrors::decode($response);
        if (!isset($data['access_token']) || !is_string($data['access_token']) || $data['access_token'] === '') {
            // O corpo não entra na exceção: poderia conter segredo.
            throw new ApiException('Conta Azul não devolveu o access_token.', $response['status']);
        }
        if (!isset($data['refresh_token']) || !is_string($data['refresh_token']) || $data['refresh_token'] === '') {
            throw new ApiException('Conta Azul não devolveu o refresh_token.', $response['status']);
        }

        return Tokens::fromResponse($data, ($this->now)());
    }

    /** @param array{status:int, body:string} $response */
    private function lancarErroDeToken(array $response): never
    {
        $erro = ResponseErrors::errorData($response['body']);
        $codigo = is_string($erro['error'] ?? null) ? $erro['error'] : '';
        $subtipo = is_string($erro['error_subtype'] ?? null) ? $erro['error_subtype'] : null;
        $descricao = is_string($erro['error_description'] ?? null) ? $erro['error_description'] : '';
        $mensagem = trim(sprintf('Conta Azul recusou o token (%s%s). %s', $codigo ?: (string) $response['status'], $subtipo ? '/' . $subtipo : '', $descricao));

        if ($codigo === 'invalid_client' || $subtipo === 'invalid_client' || $response['status'] === 401) {
            throw new CredenciaisInvalidasException($mensagem);
        }
        if ($codigo === 'invalid_grant') {
            throw new ReautorizacaoNecessariaException($mensagem, $subtipo);
        }

        // Sem o corpo: a resposta do /oauth/token pode ecoar dados da requisição.
        throw $response['status'] >= 500
            ? new ApiException($mensagem, $response['status'])
            : new ValidationException($mensagem, $response['status']);
    }
}
