<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests\Testing;

use BetoCampoy\Champs\ContaAzulSdk\Dto\AlteracaoParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\FiltroParcelas;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Parcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Rateio;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ValidationException;
use BetoCampoy\Champs\ContaAzulSdk\Support\Paginacao;
use BetoCampoy\Champs\ContaAzulSdk\Testing\FakeContaAzul;
use PHPUnit\Framework\TestCase;

final class FakeContaAzulTest extends TestCase
{
    private FakeContaAzul $conta;
    private string $caixa;
    private string $frete;
    private string $balcao;

    protected function setUp(): void
    {
        $this->conta = new FakeContaAzul();
        $this->caixa = $this->conta->adicionarConta('Caixa CO Ibitinga', 'CAIXINHA');
        $this->frete = $this->conta->adicionarCategoria('Emissão CO Ibitinga');
        $this->balcao = $this->conta->adicionarPessoa('CLIENTE BALCÃO');
    }

    private function lancamento(string $valor = '100.00', ?string $categoria = null): NovoLancamento
    {
        return NovoLancamento::aVista(TipoLancamento::RECEITA, 'Emissão balcão', new \DateTimeImmutable('2026-12-15'), new \DateTimeImmutable('2026-12-03'), $this->caixa, $this->balcao, [new Rateio($categoria ?? $this->frete, $valor)], referenciaExterna: 'caixa-1');
    }

    public function testCriarEBaixarQuitaAParcela(): void
    {
        $criado = $this->conta->criarLancamento($this->lancamento());
        $parcelaId = $criado->parcela()->id;
        self::assertSame(Parcela::STATUS_PENDENTE, $this->conta->parcela($parcelaId)->status);

        $baixa = $this->conta->baixar($parcelaId, new NovaBaixa(new \DateTimeImmutable('2026-12-03'), $this->caixa, '100.00'));

        $parcela = $this->conta->parcela($parcelaId);
        self::assertTrue($parcela->isQuitada());
        self::assertSame('caixa-1', $parcela->codigoReferencia);

        $this->conta->excluirBaixa($baixa->id);
        self::assertTrue($this->conta->parcela($parcelaId)->isEmAberto());
    }

    public function testRecusaCategoriaQueNaoExisteComoAApi(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Categoria inexistente');

        $this->conta->criarLancamento($this->lancamento(categoria: 'nao-existe'));
    }

    public function testRespostaPerdidaDepoisDeCriar(): void
    {
        $this->conta->falharNaProxima('criarLancamento', new TransportException('timeout'), executarAntes: true);

        try {
            $this->conta->criarLancamento($this->lancamento());
            self::fail('devia falhar');
        } catch (TransportException) {
        }

        self::assertCount(1, $this->conta->lancamentos, 'foi criado lá, mesmo com a falha aqui');
        $achados = $this->conta->buscarParcelas(TipoLancamento::RECEITA, new FiltroParcelas(new \DateTimeImmutable('2026-12-03'), new \DateTimeImmutable('2026-12-03')));
        self::assertSame(1, $achados->total, 'dá para encontrar e não criar de novo');
    }

    public function testAlterarExigeVersaoAtual(): void
    {
        $parcelaId = $this->conta->criarLancamento($this->lancamento())->parcela()->id;
        $parcela = $this->conta->parcela($parcelaId);

        $alterada = $this->conta->alterarParcela($parcelaId, AlteracaoParcela::novoVencimento($parcela, new \DateTimeImmutable('2026-12-20')));
        self::assertSame('2026-12-20', $alterada->vencimento?->format('Y-m-d'));

        $this->expectException(ValidationException::class);
        $this->conta->alterarParcela($parcelaId, AlteracaoParcela::novoVencimento($parcela, new \DateTimeImmutable('2026-12-21')));
    }

    public function testPerdaFechaAParcela(): void
    {
        $parcelaId = $this->conta->criarLancamento($this->lancamento())->parcela()->id;
        $parcela = $this->conta->parcela($parcelaId);

        $this->conta->alterarParcela($parcelaId, AlteracaoParcela::perda($parcela->versao, new \DateTimeImmutable('2026-12-05'), '100.00'));

        self::assertSame(Parcela::STATUS_PERDIDO, $this->conta->parcela($parcelaId)->status);
    }

    public function testPaginacaoPercorreTudo(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->conta->adicionarCategoria('Categoria ' . $i);
        }

        $todas = iterator_to_array(Paginacao::todos(fn (int $p) => $this->conta->categorias(pagina: $p, tamanhoPagina: 2)));

        self::assertCount(6, $todas);
    }
}
