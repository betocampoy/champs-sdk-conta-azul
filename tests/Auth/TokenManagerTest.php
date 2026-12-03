<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests\Auth;

use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;
use BetoCampoy\Champs\ContaAzulSdk\Auth\InMemoryTokenStore;
use BetoCampoy\Champs\ContaAzulSdk\Auth\TokenManager;
use BetoCampoy\Champs\ContaAzulSdk\Auth\Tokens;
use BetoCampoy\Champs\ContaAzulSdk\Contracts\TokenStoreInterface;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ReautorizacaoNecessariaException;
use BetoCampoy\Champs\ContaAzulSdk\Tests\FakeHttpClientAdapter;
use PHPUnit\Framework\TestCase;

final class TokenManagerTest extends TestCase
{
    private FakeHttpClientAdapter $http;
    private InMemoryTokenStore $store;
    private int $agora = 1_000_000;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClientAdapter();
        $this->store = new InMemoryTokenStore();
    }

    private function manager(?TokenStoreInterface $store = null): TokenManager
    {
        $oauth = new ContaAzulOAuth('id', 'segredo', 'https://app/cb', $this->http, now: fn () => $this->agora);

        return new TokenManager($oauth, $store ?? $this->store, 'conexao-1', fn () => $this->agora);
    }

    public function testReaproveitaTokenValidoSemChamarNada(): void
    {
        $this->store->salvar('conexao-1', new Tokens('acesso-1', 'renova-1', $this->agora + 3600, $this->agora));

        self::assertSame('acesso-1', $this->manager()->accessToken());
        self::assertSame([], $this->http->calls);
        self::assertSame(0, $this->store->atualizacoes);
    }

    public function testRenovaPertoDeExpirarEGravaORefreshNovo(): void
    {
        $this->store->salvar('conexao-1', new Tokens('acesso-1', 'renova-1', $this->agora + 30, $this->agora - 3570));
        $this->http->respondJson(200, ['access_token' => 'acesso-2', 'refresh_token' => 'renova-2', 'expires_in' => 3600]);

        self::assertSame('acesso-2', $this->manager()->accessToken());
        self::assertSame('renova-2', $this->store->get('conexao-1')->refreshToken, 'o refresh antigo morreu: o novo precisa ficar gravado');
        self::assertSame(1, $this->store->atualizacoes, 'renovação passa pela trava do store');
    }

    public function testDentroDaTravaUsaOTokenQueOutroProcessoJaRenovou(): void
    {
        // Leitura sem trava: vencido. Dentro da trava: outro processo já gravou um novo.
        $store = new class($this->agora) implements TokenStoreInterface {
            public function __construct(private readonly int $agora) {}

            public function get(string $conexao): ?Tokens
            {
                return new Tokens('acesso-velho', 'renova-velho', $this->agora - 1, 0);
            }

            public function atualizar(string $conexao, \Closure $operacao): Tokens
            {
                return $operacao(new Tokens('acesso-do-outro', 'renova-do-outro', $this->agora + 3600, $this->agora));
            }

            public function remover(string $conexao): void {}
        };

        self::assertSame('acesso-do-outro', $this->manager($store)->accessToken());
        self::assertSame([], $this->http->calls, 'não gasta o refresh token de novo');
    }

    public function testSemConexaoPedeAutorizacao(): void
    {
        $this->expectException(ReautorizacaoNecessariaException::class);
        $this->manager()->accessToken();
    }

    public function testFalhaNaRenovacaoNaoGravaNada(): void
    {
        $original = new Tokens('acesso-1', 'renova-1', $this->agora - 10, 0);
        $this->store->salvar('conexao-1', $original);
        $this->http->respondJson(400, ['error' => 'invalid_grant', 'error_subtype' => 'access_revoked']);

        try {
            $this->manager()->accessToken();
            self::fail('devia pedir reautorização');
        } catch (ReautorizacaoNecessariaException) {
        }
        self::assertSame($original, $this->store->get('conexao-1'));
    }

    public function testRecusaDeTokenValidoRenovaUmaVez(): void
    {
        $this->store->salvar('conexao-1', new Tokens('acesso-1', 'renova-1', $this->agora + 3600, $this->agora));
        $this->http->respondJson(200, ['access_token' => 'acesso-2', 'refresh_token' => 'renova-2', 'expires_in' => 3600]);

        self::assertSame('acesso-2', $this->manager()->renovarAposRecusa('acesso-1'));
    }

    public function testRecusaDeTokenQueJaFoiTrocadoNaoRenova(): void
    {
        $this->store->salvar('conexao-1', new Tokens('acesso-2', 'renova-2', $this->agora + 3600, $this->agora));

        self::assertSame('acesso-2', $this->manager()->renovarAposRecusa('acesso-1'));
        self::assertSame([], $this->http->calls);
    }

    public function testTokenNaoApareceEmDump(): void
    {
        $dump = print_r(new Tokens('acesso-secreto', 'renova-secreto', 1, 1), true);

        self::assertStringNotContainsString('secreto', $dump);
    }
}
