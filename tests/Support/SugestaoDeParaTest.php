<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Tests\Support;

use BetoCampoy\Champs\ContaAzulSdk\Support\SugestaoDePara;
use PHPUnit\Framework\TestCase;

final class SugestaoDeParaTest extends TestCase
{
    private const OPCOES = [
        'a' => 'Emissão CO Ibitinga',
        'b' => 'Emissão CO São Carlos',
        'c' => 'Outras receitas',
        'd' => 'Despesas com veículos',
    ];

    public function testIgualIgnorandoCaixaEAcento(): void
    {
        self::assertSame('a', SugestaoDePara::sugerir('emissao co ibitinga', self::OPCOES));
        self::assertSame('b', SugestaoDePara::sugerir('EMISSÃO  CO SAO CARLOS', self::OPCOES));
    }

    public function testContidoSoQuandoUnico(): void
    {
        self::assertSame('d', SugestaoDePara::sugerir('Veículos', self::OPCOES));
        self::assertNull(SugestaoDePara::sugerir('Emissão', self::OPCOES), 'duas possíveis: sem sugestão');
    }

    public function testSemNadaParecido(): void
    {
        self::assertNull(SugestaoDePara::sugerir('Aluguel', self::OPCOES));
        self::assertNull(SugestaoDePara::sugerir('  ', self::OPCOES));
    }
}
