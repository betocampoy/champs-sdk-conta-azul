<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk;

use BetoCampoy\Champs\ContaAzulSdk\Dto\AlteracaoParcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Baixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Categoria;
use BetoCampoy\Champs\ContaAzulSdk\Dto\CentroCusto;
use BetoCampoy\Champs\ContaAzulSdk\Dto\ContaConectada;
use BetoCampoy\Champs\ContaAzulSdk\Dto\ContaFinanceira;
use BetoCampoy\Champs\ContaAzulSdk\Dto\FiltroParcelas;
use BetoCampoy\Champs\ContaAzulSdk\Dto\LancamentoCriado;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaBaixa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovaPessoa;
use BetoCampoy\Champs\ContaAzulSdk\Dto\NovoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Pagina;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Parcela;
use BetoCampoy\Champs\ContaAzulSdk\Dto\ParcelaResumo;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Pessoa;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ApiException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ReautorizacaoNecessariaException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;

/**
 * As operações do Conta Azul para UMA conexão (uma empresa autorizada). Implementações:
 * ContaAzulClient (API real) e Testing\FakeContaAzul (memória, para os testes da aplicação).
 *
 * Toda operação pode lançar ReautorizacaoNecessariaException (a conexão caiu), TransportException
 * (rede) e ApiException e filhas (ValidationException 400, NotFoundException 404,
 * RateLimitException 429, AuthenticationException 401 persistente).
 *
 * Criar é a operação perigosa: num TransportException ou num 5xx, o lançamento PODE ter sido
 * criado. Não repita às cegas: confira antes (ver README, "Sem duplicar").
 *
 * @throws ReautorizacaoNecessariaException
 * @throws TransportException
 * @throws ApiException
 */
interface ContaAzulInterface
{
    public function contaConectada(): ContaConectada;

    /** @return Pagina<ContaFinanceira> */
    public function contasFinanceiras(int $pagina = 1, int $tamanhoPagina = 100, bool $apenasAtivas = true): Pagina;

    /** Saldo atual da conta, decimal com ponto ("1234.56", pode ser negativo). */
    public function saldoAtual(string $contaFinanceiraId): string;

    /**
     * @param ?string $tipo RECEITA ou DESPESA
     * @param bool $apenasFilhos só as categorias que aceitam lançamento (sem as que agrupam outras)
     * @return Pagina<Categoria>
     */
    public function categorias(?string $tipo = null, ?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100, bool $apenasFilhos = false): Pagina;

    /** @return Pagina<CentroCusto> */
    public function centrosDeCusto(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100): Pagina;

    public function criarCentroDeCusto(string $nome, ?string $codigo = null): CentroCusto;

    /** @return list<Pessoa> as pessoas com este CPF/CNPJ (normalmente 0 ou 1) */
    public function pessoasPorDocumento(string $documento): array;

    /** @return Pagina<Pessoa> busca por nome ou documento; tamanho de página: 10, 20, 50, 100, 200, 500 ou 1000 */
    public function pessoas(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100): Pagina;

    public function criarPessoa(NovaPessoa $pessoa): Pessoa;

    /** Conta a receber ou a pagar, conforme `$lancamento->tipo`. Nasce em aberto. */
    public function criarLancamento(NovoLancamento $lancamento): LancamentoCriado;

    public function parcela(string $parcelaId): Parcela;

    public function alterarParcela(string $parcelaId, AlteracaoParcela $alteracao): Parcela;

    public function baixar(string $parcelaId, NovaBaixa $baixa): Baixa;

    /** Desfaz a baixa (a parcela volta a ficar em aberto). Mexe no saldo da conta no Conta Azul. */
    public function excluirBaixa(string $baixaId): void;

    /** @return Pagina<ParcelaResumo> */
    public function buscarParcelas(TipoLancamento $tipo, FiltroParcelas $filtro): Pagina;

    /**
     * Ids dos lançamentos (contas a receber e a pagar) alterados no período. Não diz o que mudou.
     *
     * @return Pagina<string>
     */
    public function alteracoes(\DateTimeInterface $de, \DateTimeInterface $ate, int $pagina = 1, int $tamanhoPagina = 100): Pagina;
}
