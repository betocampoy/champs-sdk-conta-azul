<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests;

use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;
use BetoCampoy\Champs\ContaAzulSdk\Auth\InMemoryTokenStore;
use BetoCampoy\Champs\ContaAzulSdk\Auth\TokenManager;
use BetoCampoy\Champs\ContaAzulSdk\Auth\Tokens;
use BetoCampoy\Champs\ContaAzulSdk\ContaAzulClient;
use BetoCampoy\Champs\ContaAzulSdk\Dto\AlteracaoParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\FiltroParcelas;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaPessoa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Rateio;
use BetoCampoy\Champs\ContaAzulSdk\Enum\MetodoPagamento;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoPerfil;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\AuthenticationException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\RateLimitException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ValidationException;
use PHPUnit\Framework\TestCase;

final class ContaAzulClientTest extends TestCase
{
    private FakeHttpClientAdapter $http;
    private InMemoryTokenStore $store;
    private int $agora = 1_000_000;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClientAdapter();
        $this->store = new InMemoryTokenStore();
        $this->store->salvar('c1', new Tokens('acesso-1', 'renova-1', $this->agora + 3600, $this->agora));
    }

    private function client(): ContaAzulClient
    {
        $oauth = new ContaAzulOAuth('id', 'segredo', 'https://app/cb', $this->http, now: fn () => $this->agora);

        return new ContaAzulClient(new TokenManager($oauth, $this->store, 'c1', fn () => $this->agora), $this->http);
    }

    private function receita(): NovoLancamento
    {
        return NovoLancamento::aVista(
            TipoLancamento::RECEITA,
            'Emissão balcão',
            new \DateTimeImmutable('2026-12-15'),
            new \DateTimeImmutable('2026-12-03'),
            'conta-caixa',
            'pessoa-balcao',
            [Rateio::comCentro('cat-frete', '100.00', 'cc-unidade'), Rateio::comCentro('cat-embalagem', '20.50', 'cc-unidade'), Rateio::comCentro('cat-frete', '10.00', 'cc-unidade')],
            MetodoPagamento::DINHEIRO,
            'Recebimento 123',
            'caixa-123',
        );
    }

    public function testCriaContaAReceberNoCaminhoNovoComRateioAgrupado(): void
    {
        $this->http->respondJson(201, [
            'id' => 'evento-1',
            'versao' => 1,
            'referencia_externa' => 'caixa-123',
            'condicao_pagamento' => ['quantidade_parcelas' => 1, 'parcelas' => [['id' => 'parcela-1', 'versao' => 1, 'indice' => 1, 'status' => 'EM_ABERTO', 'data_vencimento' => '2026-12-03']]],
        ]);

        $criado = $this->client()->criarLancamento($this->receita());

        $call = $this->http->lastCall();
        self::assertSame('POST', $call['method']);
        self::assertSame('https://api-v2.contaazul.com/v1/financeiro/contas-a-receber', $call['url']);
        self::assertSame('Bearer acesso-1', $call['options']['headers']['Authorization']);
        $corpo = $call['options']['json'];
        self::assertSame(130.5, $corpo['valor']);
        self::assertSame('pessoa-balcao', $corpo['id_cliente']);
        self::assertArrayNotHasKey('id_fornecedor', $corpo);
        self::assertSame('2026-12-15', $corpo['data_competencia']);
        self::assertSame('caixa-123', $corpo['referencia_externa']);
        self::assertCount(2, $corpo['rateio'], 'categoria repetida foi somada (a API recusa repetição)');
        self::assertSame(['id_categoria' => 'cat-frete', 'valor' => 110.0, 'rateio_centro_custo' => [['id_centro_custo' => 'cc-unidade', 'valor' => 110.0]]], $corpo['rateio'][0]);
        self::assertSame([[
            'descricao' => 'Emissão balcão',
            'data_vencimento' => '2026-12-03',
            'conta_financeira' => 'conta-caixa',
            'detalhe_valor' => ['valor_bruto' => 130.5],
            'metodo_pagamento' => 'DINHEIRO',
        ]], $corpo['condicao_pagamento']['parcelas']);

        self::assertSame('evento-1', $criado->id);
        self::assertSame('parcela-1', $criado->parcela()->id);
    }

    public function testContaAPagarUsaFornecedor(): void
    {
        $this->http->respondJson(201, ['id' => 'evento-2', 'condicao_pagamento' => ['parcelas' => [['id' => 'p-2']]]]);

        $this->client()->criarLancamento(NovoLancamento::aVista(TipoLancamento::DESPESA, 'Diária', new \DateTimeImmutable('2026-12-15'), new \DateTimeImmutable('2026-12-03'), 'conta-caixa', 'fornecedor-1', [new Rateio('cat-diaria', '70.00')]));

        $call = $this->http->lastCall();
        self::assertSame('https://api-v2.contaazul.com/v1/financeiro/contas-a-pagar', $call['url']);
        self::assertSame('fornecedor-1', $call['options']['json']['id_fornecedor']);
        self::assertArrayNotHasKey('rateio_centro_custo', $call['options']['json']['rateio'][0]);
    }

    public function testBaixaComJurosSeparadosENsu(): void
    {
        $this->http->respondJson(200, ['id' => 'baixa-1', 'versao' => 1, 'data_pagamento' => '2026-12-02', 'composicao_valor' => ['valor_bruto' => 300.0, 'juros' => 4.5]]);

        $baixa = $this->client()->baixar('parcela-1', new NovaBaixa(new \DateTimeImmutable('2026-12-02'), 'conta-sicredi', '300.00', MetodoPagamento::BOLETO_BANCARIO, juros: '4.50', nsu: '251006142'));

        $call = $this->http->lastCall();
        self::assertSame('https://api-v2.contaazul.com/v1/financeiro/eventos-financeiros/parcelas/parcela-1/baixa', $call['url']);
        self::assertSame([
            'data_pagamento' => '2026-12-02',
            'composicao_valor' => ['valor_bruto' => 300.0, 'juros' => 4.5],
            'conta_financeira' => 'conta-sicredi',
            'metodo_pagamento' => 'BOLETO_BANCARIO',
            'nsu' => '251006142',
        ], $call['options']['json']);
        self::assertSame('baixa-1', $baixa->id);
        self::assertSame('300.00', $baixa->valorBruto);
    }

    public function testLeParcelaComVersaoEReferencia(): void
    {
        $this->http->respondJson(200, [
            'id' => 'parcela-1', 'versao' => 3, 'status' => 'QUITADO', 'valor_pago' => 300, 'nao_pago' => 0,
            'data_vencimento' => '2026-12-10', 'valor_composicao' => ['valor_bruto' => 300],
            'conta_financeira' => ['id' => 'conta-sicredi'], 'conciliado' => false,
            'evento' => ['id' => 'evento-1', 'tipo' => 'RECEITA', 'codigo_referencia' => 'fatura-45'],
            'baixas' => [['id' => 'baixa-1', 'versao' => 1, 'data_pagamento' => '2026-12-02']],
        ]);

        $parcela = $this->client()->parcela('parcela-1');

        self::assertSame(3, $parcela->versao);
        self::assertTrue($parcela->isQuitada());
        self::assertSame('300.00', $parcela->valorBruto);
        self::assertSame('conta-sicredi', $parcela->contaFinanceiraId);
        self::assertSame('fatura-45', $parcela->codigoReferencia);
        self::assertSame('baixa-1', $parcela->baixas[0]->id);
    }

    public function testAlteraVencimentoMandandoVersaoEValor(): void
    {
        $this->http->respondJson(200, ['id' => 'parcela-1', 'versao' => 4]);

        $this->client()->alterarParcela('parcela-1', new AlteracaoParcela(3, '300.00', new \DateTimeImmutable('2026-12-20')));

        $call = $this->http->lastCall();
        self::assertSame('PATCH', $call['method']);
        self::assertSame(['versao' => 3, 'composicao_valor' => ['valor_bruto' => 300.0], 'vencimento' => '2026-12-20'], $call['options']['json']);
    }

    public function testPerdaVaiSozinhaComAVersao(): void
    {
        $this->http->respondJson(200, ['id' => 'parcela-1', 'versao' => 3, 'perda' => ['data' => '2026-12-03', 'valor' => 1]]);

        $this->client()->alterarParcela('parcela-1', AlteracaoParcela::perda(2, new \DateTimeImmutable('2026-12-03'), '1.00'));

        self::assertSame(['versao' => 2, 'perda' => ['data' => '2026-12-03', 'valor' => 1.0]], $this->http->lastCall()['options']['json']);
    }

    public function testPerdaJuntoComOutroCampoEhRecusadaAntesDeChamar(): void
    {
        $this->expectExceptionMessage('A perda vai sozinha');

        new AlteracaoParcela(2, '1.00', new \DateTimeImmutable('2026-12-20'), perdaEm: new \DateTimeImmutable('2026-12-03'), perdaValor: '1.00');
    }

    public function testBuscaComFiltrosRepetidosEPaginaNormalizada(): void
    {
        $this->http->respondJson(200, ['itens_totais' => 120, 'itens' => [['id' => 'p-1', 'status_traduzido' => 'EM_ABERTO', 'total' => 10, 'cliente' => ['id' => 'x', 'nome' => 'Cliente X'], 'categorias' => [['id' => 'c', 'nome' => 'Frete']]]]]);

        $pagina = $this->client()->buscarParcelas(TipoLancamento::RECEITA, new FiltroParcelas(new \DateTimeImmutable('2026-12-01'), new \DateTimeImmutable('2026-12-31'), status: ['EM_ABERTO', 'ATRASADO']));

        $url = $this->http->lastCall()['url'];
        self::assertStringStartsWith('https://api-v2.contaazul.com/v1/financeiro/eventos-financeiros/contas-a-receber/buscar?', $url);
        self::assertStringContainsString('data_vencimento_de=2026-12-01&data_vencimento_ate=2026-12-31', $url);
        self::assertStringContainsString('status=EM_ABERTO&status=ATRASADO', $url);
        self::assertSame(120, $pagina->total);
        self::assertTrue($pagina->temProxima());
        self::assertSame('Cliente X', $pagina->itens[0]->pessoaNome);
        self::assertSame(['Frete'], $pagina->itens[0]->categorias);
    }

    public function testListagensComFormatosDiferentes(): void
    {
        $this->http
            ->respondJson(200, ['itens_totais' => 1, 'itens' => [['id' => 'cat-1', 'nome' => 'Frete', 'tipo' => 'RECEITA']]])
            ->respondJson(200, ['itens_totais' => 1, 'items' => [['id' => 'cc-1', 'nome' => 'CO Ibitinga', 'ativo' => true]]])
            ->respondJson(200, ['totalItems' => 1, 'items' => [['id' => 'pe-1', 'nome' => 'EMPRESA', 'documento' => '12.345.678/0001-95', 'perfis' => ['Cliente']]]])
            ->respondJson(200, ['saldo_atual' => -15.5]);

        $client = $this->client();
        self::assertSame('Frete', $client->categorias('RECEITA')->itens[0]->nome);
        self::assertStringContainsString('permite_apenas_filhos=false', $this->http->lastCall()['url']);
        self::assertSame('CO Ibitinga', $client->centrosDeCusto()->itens[0]->nome);
        $pessoas = $client->pessoasPorDocumento('12.345.678/0001-95');
        self::assertStringContainsString('documentos=12345678000195', $this->http->lastCall()['url']);
        self::assertSame('pe-1', $pessoas[0]->id);
        self::assertSame('-15.50', $client->saldoAtual('conta-1'));
    }

    public function testTamanhoDePaginaDePessoasRestrito(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->client()->pessoas(tamanhoPagina: 5);
    }

    public function testCriaPessoaJuridicaPeloDocumento(): void
    {
        $this->http->respondJson(201, ['id' => 'pe-2', 'nome' => 'EMPRESA', 'cnpj' => '12345678000195', 'perfis' => [['id' => 'x', 'tipo_perfil' => 'Cliente']]]);

        $pessoa = $this->client()->criarPessoa(NovaPessoa::comDocumento('EMPRESA', '12.345.678/0001-95', TipoPerfil::CLIENTE));

        self::assertSame(['nome' => 'EMPRESA', 'tipo_pessoa' => 'Jurídica', 'perfis' => [['tipo_perfil' => 'Cliente']], 'cnpj' => '12345678000195'], $this->http->lastCall()['options']['json']);
        self::assertSame(['Cliente'], $pessoa->perfis);
        self::assertSame('12345678000195', $pessoa->documento);
    }

    public function testAlteracoesNoHorarioDeBrasilia(): void
    {
        $this->http->respondJson(200, ['itens_totais' => 2, 'itens' => [['id' => 'e-1'], ['id' => 'e-2']]]);

        $ids = $this->client()->alteracoes(new \DateTimeImmutable('2026-12-03T12:00:00Z'), new \DateTimeImmutable('2026-12-03T13:00:00Z'));

        self::assertStringContainsString('data_inicio=2026-12-03T09%3A00%3A00', $this->http->lastCall()['url']);
        self::assertSame(['e-1', 'e-2'], $ids->itens);
    }

    public function test401RenovaUmaVezERepete(): void
    {
        $this->http
            ->respondJson(401, ['error' => 'token inválido'])
            ->respondJson(200, ['access_token' => 'acesso-2', 'refresh_token' => 'renova-2', 'expires_in' => 3600])
            ->respondJson(200, ['id_empresa' => 'emp-1', 'razao_social' => 'EMPRESA']);

        self::assertSame('emp-1', $this->client()->contaConectada()->idEmpresa);
        self::assertSame('Bearer acesso-2', $this->http->lastCall()['options']['headers']['Authorization']);
        self::assertSame('renova-2', $this->store->get('c1')->refreshToken);
    }

    public function test401DepoisDeRenovarSobe(): void
    {
        $this->http
            ->respondJson(401, ['error' => 'x'])
            ->respondJson(200, ['access_token' => 'acesso-2', 'refresh_token' => 'renova-2', 'expires_in' => 3600])
            ->respondJson(401, ['error' => 'x']);

        $this->expectException(AuthenticationException::class);
        $this->client()->contaConectada();
    }

    public function testErroDeValidacaoComAMensagemDoContaAzul(): void
    {
        $this->http->respondJson(400, ['error' => 'Categoria inexistente']);

        try {
            $this->client()->criarLancamento($this->receita());
            self::fail('devia recusar');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Categoria inexistente', $e->getMessage());
            self::assertSame(400, $e->getHttpStatus());
        }
    }

    public function testLimiteDeChamadasTrazORetryAfter(): void
    {
        $this->http->respondJson(429, ['error' => 'too_many_requests', 'error_description' => 'Limite'], ['Retry-After' => ['7']]);

        try {
            $this->client()->contasFinanceiras();
            self::fail('devia lançar 429');
        } catch (RateLimitException $e) {
            self::assertSame(7, $e->getRetryAfter());
        }
        self::assertCount(1, $this->http->calls, 'o SDK não repete sozinho');
    }

    public function testQuedaDeRedeSobeSemRepetir(): void
    {
        $this->http->failTransport('timeout');

        try {
            $this->client()->criarLancamento($this->receita());
            self::fail('devia lançar TransportException');
        } catch (TransportException) {
        }
        self::assertCount(1, $this->http->calls, 'POST nunca é repetido às cegas');
    }
}
