<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests\Envio;

use BetoCampoy\Champs\ContaAzulSdk\Dto\AlteracaoParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Parcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Rateio;
use BetoCampoy\Champs\ContaAzulSdk\Envio\CriterioBusca;
use BetoCampoy\Champs\ContaAzulSdk\Envio\Orquestrador;
use BetoCampoy\Champs\ContaAzulSdk\Envio\SituacaoEnvio;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ApiException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\RateLimitException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ReautorizacaoNecessariaException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;
use BetoCampoy\Champs\ContaAzulSdk\Testing\FakeContaAzul;
use BetoCampoy\Champs\ContaAzulSdk\Testing\RegistroEnvioEmMemoria;
use PHPUnit\Framework\TestCase;

final class OrquestradorTest extends TestCase
{
    private FakeContaAzul $conta;
    private string $banco;
    private string $categoria;
    private string $cliente;
    private \DateTimeImmutable $agora;
    private RegistroEnvioEmMemoria $registro;
    private Orquestrador $orquestrador;

    protected function setUp(): void
    {
        $this->conta = new FakeContaAzul();
        $this->banco = $this->conta->adicionarConta('Sicredi');
        $this->categoria = $this->conta->adicionarCategoria('Emissão CO Ibitinga');
        $this->cliente = $this->conta->adicionarPessoa('CLIENTE FATURADO', '12345678000195');
        $this->agora = new \DateTimeImmutable('2026-12-05 10:00:00');
        $this->registro = new RegistroEnvioEmMemoria('fatura-1');
        $this->orquestrador = new Orquestrador($this->conta, $this->registro, 600, fn () => $this->agora);
    }

    private function lancamento(?string $categoria = null, string $referencia = 'fatura-1'): NovoLancamento
    {
        return NovoLancamento::aVista(TipoLancamento::RECEITA, 'Fatura 1', new \DateTimeImmutable('2026-11-15'), new \DateTimeImmutable('2026-12-01'), $this->banco, $this->cliente, [new Rateio($categoria ?? $this->categoria, '150.00')], referenciaExterna: $referencia);
    }

    private function baixa(): NovaBaixa
    {
        return new NovaBaixa(new \DateTimeImmutable('2026-12-01'), $this->banco, '150.00', juros: '1.50', nsu: '261234567');
    }

    public function testLancaGravandoEnviandoAntesDoPost(): void
    {
        self::assertSame(SituacaoEnvio::LANCADO, $this->orquestrador->lancar($this->registro, $this->lancamento()));
        self::assertSame(['enviando', 'lancado'], $this->registro->gravadas);
        self::assertNotNull($this->registro->parcelaId);

        // De novo: já está lá, não cria outro.
        $this->orquestrador->lancar($this->registro, $this->lancamento());
        self::assertCount(1, $this->conta->lancamentos);
    }

    public function testRecusaReferenciaDiferenteDaDoRegistro(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->orquestrador->lancar($this->registro, $this->lancamento(referencia: 'fatura-2'));
    }

    public function testQuedaDepoisDeCriarNaoDuplica(): void
    {
        $this->conta->falharNaProxima('criarLancamento', new TransportException('timeout'), executarAntes: true);
        self::assertSame(SituacaoEnvio::VERIFICAR, $this->orquestrador->lancar($this->registro, $this->lancamento()));
        self::assertNull($this->registro->parcelaId);

        // Próxima rodada: confere pela busca + referência, acha e não cria de novo.
        self::assertSame(SituacaoEnvio::LANCADO, $this->orquestrador->lancar($this->registro, $this->lancamento()));
        self::assertCount(1, $this->conta->lancamentos);
        self::assertSame(array_key_first($this->conta->parcelas), $this->registro->parcelaId);
    }

    public function testQuedaSemTerCriadoEsperaACarenciaEDepoisReenvia(): void
    {
        $this->conta->falharNaProxima('criarLancamento', new ApiException('Conta Azul respondeu 502', 502));
        self::assertSame(SituacaoEnvio::VERIFICAR, $this->orquestrador->lancar($this->registro, $this->lancamento()));

        // Dentro da carência, "não achei" ainda não quer dizer "não foi criado".
        $this->agora = $this->agora->modify('+5 minutes');
        self::assertSame(SituacaoEnvio::VERIFICAR, $this->orquestrador->lancar($this->registro, $this->lancamento()));
        self::assertCount(0, $this->conta->lancamentos);

        $this->agora = $this->agora->modify('+10 minutes');
        self::assertSame(SituacaoEnvio::LANCADO, $this->orquestrador->lancar($this->registro, $this->lancamento()));
        self::assertCount(1, $this->conta->lancamentos);
        self::assertSame(2, $this->registro->tentativas);
    }

    public function testDuplicataLaViraAcaoManual(): void
    {
        $this->conta->criarLancamento($this->lancamento());
        $this->conta->criarLancamento($this->lancamento());
        $this->registro->situacao = SituacaoEnvio::ENVIANDO;

        self::assertSame(SituacaoEnvio::ACAO_MANUAL, $this->orquestrador->verificar($this->registro, CriterioBusca::doLancamento($this->lancamento())));
        self::assertStringContainsString('2 lançamentos', (string) $this->registro->erro);
        // Ação manual não é reenviada.
        $this->orquestrador->lancar($this->registro, $this->lancamento());
        self::assertCount(2, $this->conta->lancamentos);
    }

    public function testLimiteDeChamadasVoltaParaPendenteESobe(): void
    {
        $this->conta->falharNaProxima('criarLancamento', new RateLimitException('Conta Azul respondeu 429', 429, '', 30));
        try {
            $this->orquestrador->lancar($this->registro, $this->lancamento());
            self::fail('O 429 deveria subir para a rotina esperar.');
        } catch (RateLimitException $e) {
            self::assertSame(30, $e->getRetryAfter());
        }
        self::assertSame(SituacaoEnvio::PENDENTE, $this->registro->situacao);
        self::assertSame(['enviando', 'pendente'], $this->registro->gravadas);
    }

    public function testConexaoCaidaVoltaParaPendenteESobe(): void
    {
        $this->conta->falharNaProxima('criarLancamento', new ReautorizacaoNecessariaException('Reconecte', 'access_revoked'));
        $this->expectException(ReautorizacaoNecessariaException::class);
        try {
            $this->orquestrador->lancar($this->registro, $this->lancamento());
        } finally {
            self::assertSame(SituacaoEnvio::PENDENTE, $this->registro->situacao);
        }
    }

    public function testRecusaDoContaAzulViraErroComAMensagem(): void
    {
        self::assertSame(SituacaoEnvio::ERRO, $this->orquestrador->lancar($this->registro, $this->lancamento('categoria-que-nao-existe')));
        self::assertStringContainsString('Categoria inexistente', (string) $this->registro->erro);

        // Corrigida a causa, vai.
        self::assertSame(SituacaoEnvio::LANCADO, $this->orquestrador->lancar($this->registro, $this->lancamento()));
        self::assertNull($this->registro->erro);
    }

    public function testBaixaCujaRespostaSePerdeuNaoEDuplicada(): void
    {
        $this->orquestrador->lancar($this->registro, $this->lancamento());
        $this->conta->falharNaProxima('baixar', new TransportException('timeout'), executarAntes: true);

        self::assertSame(SituacaoEnvio::LANCADO, $this->orquestrador->baixar($this->registro, $this->baixa()));
        self::assertSame(SituacaoEnvio::BAIXADO, $this->orquestrador->baixar($this->registro, $this->baixa()));
        self::assertCount(1, $this->conta->baixas);
        self::assertSame(array_key_first($this->conta->baixas), $this->registro->baixaId);
        self::assertTrue($this->conta->parcela((string) $this->registro->parcelaId)->isQuitada());
    }

    public function testBaixarAntesDeLancarELogico(): void
    {
        $this->expectException(\LogicException::class);
        $this->orquestrador->baixar($this->registro, $this->baixa());
    }

    public function testAlterarLeAVersaoAtual(): void
    {
        $this->orquestrador->lancar($this->registro, $this->lancamento());
        $novo = new \DateTimeImmutable('2026-12-10');

        self::assertSame(SituacaoEnvio::LANCADO, $this->orquestrador->alterar($this->registro, static fn (Parcela $p) => AlteracaoParcela::novoVencimento($p, $novo)));
        self::assertSame('2026-12-10', $this->conta->parcela((string) $this->registro->parcelaId)->vencimento?->format('Y-m-d'));

        // Nada a mudar: nenhuma chamada de alteração.
        $antes = count($this->conta->chamadas);
        $this->orquestrador->alterar($this->registro, static fn () => null);
        self::assertSame(['parcela'], array_slice($this->conta->chamadas, $antes));
    }

    public function testCancelarExcluiABaixaEMarcaPerda(): void
    {
        $this->orquestrador->lancar($this->registro, $this->lancamento());
        $this->orquestrador->baixar($this->registro, $this->baixa());

        self::assertSame(SituacaoEnvio::PERDIDO, $this->orquestrador->cancelar($this->registro, new \DateTimeImmutable('2026-12-05')));
        $parcela = $this->conta->parcela((string) $this->registro->parcelaId);
        self::assertSame(Parcela::STATUS_PERDIDO, $parcela->status);
        self::assertSame([], $parcela->baixas);
        self::assertNull($this->registro->baixaId);

        // Já perdido: nada mais é feito.
        $antes = count($this->conta->chamadas);
        $this->orquestrador->cancelar($this->registro, new \DateTimeImmutable('2026-12-05'));
        self::assertCount($antes, $this->conta->chamadas);
    }

    public function testCancelarOQueNuncaFoiSoMarca(): void
    {
        self::assertSame(SituacaoEnvio::PERDIDO, $this->orquestrador->cancelar($this->registro, new \DateTimeImmutable('2026-12-05')));
        self::assertSame([], $this->conta->chamadas);
    }

    public function testCancelarEnvioIncertoConfereAntes(): void
    {
        $this->conta->falharNaProxima('criarLancamento', new TransportException('timeout'), executarAntes: true);
        $this->orquestrador->lancar($this->registro, $this->lancamento());

        self::assertSame(SituacaoEnvio::PERDIDO, $this->orquestrador->cancelar($this->registro, new \DateTimeImmutable('2026-12-05'), CriterioBusca::doLancamento($this->lancamento())));
        self::assertSame(Parcela::STATUS_PERDIDO, $this->conta->parcela((string) $this->registro->parcelaId)->status);
    }

    public function testLancamentoApagadoLaViraAcaoManual(): void
    {
        $this->orquestrador->lancar($this->registro, $this->lancamento());
        unset($this->conta->parcelas[(string) $this->registro->parcelaId]);

        self::assertSame(SituacaoEnvio::ACAO_MANUAL, $this->orquestrador->baixar($this->registro, $this->baixa()));
        self::assertStringContainsString('não existe mais', (string) $this->registro->erro);
    }
}
