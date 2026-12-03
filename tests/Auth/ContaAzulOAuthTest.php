<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests\Auth;

use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ApiException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\CredenciaisInvalidasException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ReautorizacaoNecessariaException;
use BetoCampoy\Champs\ContaAzulSdk\Tests\FakeHttpClientAdapter;
use PHPUnit\Framework\TestCase;

final class ContaAzulOAuthTest extends TestCase
{
    private FakeHttpClientAdapter $http;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClientAdapter();
    }

    private function oauth(): ContaAzulOAuth
    {
        return new ContaAzulOAuth('cliente-id', 'segredo', 'https://app.exemplo/conta-azul/callback', $this->http, now: static fn () => 1_000_000);
    }

    public function testUrlDeAutorizacaoNoFormatoDaDocumentacao(): void
    {
        $url = $this->oauth()->urlAutorizacao('estado-123');

        self::assertStringStartsWith('https://login.contaazul.com/#/oauth/authorize?', $url);
        self::assertStringContainsString('response_type=code', $url);
        self::assertStringContainsString('client_id=cliente-id', $url);
        self::assertStringContainsString('redirect_uri=https%3A%2F%2Fapp.exemplo%2Fconta-azul%2Fcallback', $url);
        self::assertStringContainsString('state=estado-123', $url);
        self::assertStringContainsString('scope=openid+profile+aws.cognito.signin.user.admin', $url, 'escopo com +, como na documentação');
    }

    public function testSemCredenciaisNaoQuebraNaConstrucaoSoNoUso(): void
    {
        $oauth = new ContaAzulOAuth('', '', '', $this->http);

        self::assertFalse($oauth->isConfigurado());
        self::assertTrue($this->oauth()->isConfigurado());
        $this->expectException(CredenciaisInvalidasException::class);
        $oauth->urlAutorizacao('estado');
    }

    public function testStateEhObrigatorioEAleatorio(): void
    {
        self::assertNotSame(ContaAzulOAuth::novoState(), ContaAzulOAuth::novoState());
        self::assertSame(48, strlen(ContaAzulOAuth::novoState()));

        $this->expectException(\InvalidArgumentException::class);
        $this->oauth()->urlAutorizacao('');
    }

    public function testTrocaOCodigoComBasicAuthEFormulario(): void
    {
        $this->http->respondJson(200, ['access_token' => 'acesso-1', 'refresh_token' => 'renova-1', 'expires_in' => 3600, 'token_type' => 'Bearer']);

        $tokens = $this->oauth()->trocarCodigo('codigo-do-callback');

        $call = $this->http->lastCall();
        self::assertSame('POST', $call['method']);
        self::assertSame('https://api-v2.contaazul.com/oauth/token', $call['url']);
        self::assertSame('Basic ' . base64_encode('cliente-id:segredo'), $call['options']['headers']['Authorization']);
        self::assertSame(['grant_type' => 'authorization_code', 'code' => 'codigo-do-callback', 'redirect_uri' => 'https://app.exemplo/conta-azul/callback'], $call['options']['form']);
        self::assertSame('acesso-1', $tokens->accessToken);
        self::assertSame('renova-1', $tokens->refreshToken);
        self::assertSame(1_003_600, $tokens->expiresAt);
    }

    public function testRenovaComORefreshToken(): void
    {
        $this->http->respondJson(200, ['access_token' => 'acesso-2', 'refresh_token' => 'renova-2', 'expires_in' => 3600]);

        $tokens = $this->oauth()->renovar('renova-1');

        self::assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'renova-1'], $this->http->lastCall()['options']['form']);
        self::assertSame('renova-2', $tokens->refreshToken, 'o refresh token é rotacionado');
    }

    public function testAcessoRevogadoPedeReautorizacao(): void
    {
        $this->http->respondJson(400, ['error' => 'invalid_grant', 'error_subtype' => 'access_revoked', 'error_description' => 'Acesso revogado']);

        try {
            $this->oauth()->renovar('renova-1');
            self::fail('devia pedir reautorização');
        } catch (ReautorizacaoNecessariaException $e) {
            self::assertSame('access_revoked', $e->getMotivo());
            self::assertStringNotContainsString('renova-1', $e->getMessage(), 'segredo nunca vai para a mensagem');
        }
    }

    public function testRefreshTokenGastoPedeReautorizacao(): void
    {
        $this->http->respondJson(400, ['error' => 'invalid_grant', 'error_subtype' => 'invalid_refresh_token']);

        $this->expectException(ReautorizacaoNecessariaException::class);
        $this->oauth()->renovar('renova-velho');
    }

    public function testClienteInvalidoEhErroDeConfiguracao(): void
    {
        $this->http->respondJson(400, ['error' => 'invalid_grant', 'error_subtype' => 'invalid_client']);

        $this->expectException(CredenciaisInvalidasException::class);
        $this->oauth()->renovar('renova-1');
    }

    public function testRespostaSemRefreshTokenNaoEhAceita(): void
    {
        $this->http->respondJson(200, ['access_token' => 'acesso-1', 'expires_in' => 3600]);

        $this->expectException(ApiException::class);
        $this->oauth()->trocarCodigo('codigo');
    }

    public function testRevogarEhIdempotente(): void
    {
        $this->http->respondEmpty(204)->respondJson(404, ['error' => 'sem conexão']);

        $this->oauth()->revogar('acesso-1', 'empresa-9');
        $this->oauth()->revogar('acesso-1', 'empresa-9');

        self::assertSame('DELETE', $this->http->calls[0]['method']);
        self::assertSame('https://api-v2.contaazul.com/oauth/connections/empresa-9', $this->http->calls[0]['url']);
        self::assertSame('Bearer acesso-1', $this->http->calls[0]['options']['headers']['Authorization']);
    }
}
