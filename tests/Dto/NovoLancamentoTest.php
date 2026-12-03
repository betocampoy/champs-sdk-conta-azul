<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests\Dto;

use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Rateio;
use BetoCampoy\Champs\ContaAzulSdk\Dto\RateioCentroCusto;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoPessoa;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NovoLancamentoTest extends TestCase
{
    private function data(string $dia = '2026-12-03'): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dia);
    }

    public function testParcelasPrecisamSomarORateio(): void
    {
        $this->expectExceptionMessage('As parcelas (90.00) não somam o valor do rateio (100.00).');

        new NovoLancamento(TipoLancamento::RECEITA, 'X', $this->data(), 'conta', 'pessoa', [new Rateio('cat', '100.00')], [new NovaParcela('X', $this->data(), 'conta', '90.00')]);
    }

    public function testDuasParcelasSemErroDeArredondamento(): void
    {
        $lancamento = new NovoLancamento(TipoLancamento::RECEITA, 'X', $this->data(), 'conta', 'pessoa', [new Rateio('cat', '0.30')], [
            new NovaParcela('1/2', $this->data(), 'conta', '0.10'),
            new NovaParcela('2/2', $this->data('2027-01-03'), 'conta', '0.20'),
        ]);

        self::assertSame('0.30', $lancamento->valor());
    }

    public function testCategoriaRepetidaSemAgruparEhRecusada(): void
    {
        $this->expectExceptionMessage('Categoria repetida');

        new NovoLancamento(TipoLancamento::RECEITA, 'X', $this->data(), 'conta', 'pessoa', [new Rateio('cat', '1.00'), new Rateio('cat', '2.00')], [new NovaParcela('X', $this->data(), 'conta', '3.00')]);
    }

    public function testAgruparSomaCategoriasECentros(): void
    {
        $agrupado = Rateio::agrupar([
            Rateio::comCentro('frete', '100.00', 'unidade-a'),
            Rateio::comCentro('embalagem', '5.00', null),
            Rateio::comCentro('frete', '50.00', 'unidade-b'),
            Rateio::comCentro('frete', '0.10', 'unidade-a'),
        ]);

        self::assertCount(2, $agrupado);
        self::assertSame('150.10', $agrupado[0]->valor());
        self::assertSame(['unidade-a' => '100.10', 'unidade-b' => '50.00'], array_combine(
            array_map(static fn (RateioCentroCusto $c) => $c->centroCustoId, $agrupado[0]->centrosCusto),
            array_map(static fn (RateioCentroCusto $c) => $c->valor(), $agrupado[0]->centrosCusto),
        ));
        self::assertSame([], $agrupado[1]->centrosCusto);
    }

    public function testCentrosNaoPassamDoValorDaCategoria(): void
    {
        $this->expectExceptionMessage('passam do valor da categoria');

        new Rateio('cat', '10.00', [new RateioCentroCusto('a', '6.00'), new RateioCentroCusto('b', '5.00')]);
    }

    /** @return iterable<string, array{string}> */
    public static function valoresInvalidos(): iterable
    {
        yield 'vírgula' => ['10,50'];
        yield 'três casas' => ['10.555'];
        yield 'negativo' => ['-1.00'];
        yield 'zero' => ['0'];
        yield 'texto' => ['abc'];
    }

    #[DataProvider('valoresInvalidos')]
    public function testValorDaCategoriaInvalido(string $valor): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Rateio('cat', $valor);
    }

    public function testBaixaAceitaZeroDeJurosMasNaoNegativo(): void
    {
        $baixa = new NovaBaixa($this->data(), 'conta', '10.00');
        self::assertSame(['valor_bruto' => 10.0], $baixa->toArray()['composicao_valor']);

        $this->expectException(\InvalidArgumentException::class);
        new NovaBaixa($this->data(), 'conta', '10.00', juros: '-1');
    }

    public function testTipoPessoaPeloDocumento(): void
    {
        self::assertSame(TipoPessoa::FISICA, TipoPessoa::doDocumento('123.456.789-09'));
        self::assertSame(TipoPessoa::JURIDICA, TipoPessoa::doDocumento('12.345.678/0001-95'));
        $this->expectException(\InvalidArgumentException::class);
        TipoPessoa::doDocumento('123');
    }
}
