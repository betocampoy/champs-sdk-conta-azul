<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk\Testing;

use BetoCampoy\Champs\ContaAzulSdk\ContaAzulInterface;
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
use BetoCampoy\Champs\ContaAzulSdk\Dto\ParcelaCriada;
use BetoCampoy\Champs\ContaAzulSdk\Dto\ParcelaResumo;
use BetoCampoy\Champs\ContaAzulSdk\Dto\Pessoa;
use BetoCampoy\Champs\ContaAzulSdk\Enum\TipoLancamento;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\NotFoundException;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\ValidationException;
use BetoCampoy\Champs\ContaAzulSdk\Support\Valor;

/**
 * Conta Azul em memória, para os testes da APLICAÇÃO (o fluxo dela, sem HTTP).
 *
 * - Cadastre o que o de-para precisa com `adicionarConta()`, `adicionarCategoria()`...
 * - Confira o que foi enviado em `$lancamentos`, `$baixas` e `$chamadas`.
 * - Simule falhas com `falharNaProxima('criarLancamento', new TransportException(...))`; use
 *   `$criarAntesDeFalhar = true` para o caso perigoso: o lançamento foi criado lá, mas a
 *   resposta não chegou.
 *
 * Valida como a API: conta, categoria, centro de custo e pessoa precisam existir (400 se não).
 */
final class FakeContaAzul implements ContaAzulInterface
{
    /** @var array<string, ContaFinanceira> */
    public array $contas = [];
    /** @var array<string, string> id => saldo */
    public array $saldos = [];
    /** @var array<string, Categoria> */
    public array $categorias = [];
    /** @var array<string, CentroCusto> */
    public array $centros = [];
    /** @var array<string, Pessoa> */
    public array $pessoas = [];
    /** @var array<string, array{lancamento: NovoLancamento, parcelas: list<string>, alteradoEm: \DateTimeImmutable}> */
    public array $lancamentos = [];
    /** @var array<string, array{lancamentoId: string, versao: int, centavos: int, vencimento: \DateTimeImmutable, descricao: string, contaId: string, perdaCentavos: int, baixas: list<string>}> */
    public array $parcelas = [];
    /** @var array<string, array{parcelaId: string, baixa: NovaBaixa}> */
    public array $baixas = [];
    /** @var list<string> nome de cada operação chamada, em ordem */
    public array $chamadas = [];

    /** @var array<string, array{erro: \Throwable, executarAntes: bool}> */
    private array $falhas = [];
    private int $sequencia = 0;

    /** @var \Closure(): \DateTimeImmutable */
    private \Closure $agora;

    public function __construct(
        private readonly ContaConectada $empresa = new ContaConectada('empresa-fake', 'EMPRESA FAKE LTDA', 'Empresa Fake', '12345678000195', null),
        ?\Closure $agora = null,
    ) {
        $this->agora = $agora ?? static fn () => new \DateTimeImmutable();
    }

    // ---- preparação ---------------------------------------------------------------------------

    public function adicionarConta(string $nome, string $tipo = 'CONTA_CORRENTE', string $saldo = '0.00'): string
    {
        $id = $this->novoId('conta');
        $this->contas[$id] = new ContaFinanceira($id, $nome, $tipo, null, null, null, true, $this->contas === []);
        $this->saldos[$id] = $saldo;

        return $id;
    }

    public function adicionarCategoria(string $nome, string $tipo = 'RECEITA'): string
    {
        $id = $this->novoId('categoria');
        $this->categorias[$id] = new Categoria($id, $nome, $tipo, null, null);

        return $id;
    }

    public function adicionarCentroDeCusto(string $nome): string
    {
        return $this->criarCentroDeCusto($nome)->id;
    }

    public function adicionarPessoa(string $nome, ?string $documento = null, string ...$perfis): string
    {
        $id = $this->novoId('pessoa');
        $this->pessoas[$id] = new Pessoa($id, $nome, $documento === null ? null : (string) preg_replace('/\D/', '', $documento), array_values($perfis) ?: ['Cliente'], true);

        return $id;
    }

    /**
     * A próxima chamada de `$operacao` lança `$erro`. Com `$executarAntes`, a operação acontece
     * e só a resposta "se perde" (o caso que exige conferir antes de repetir).
     */
    public function falharNaProxima(string $operacao, \Throwable $erro, bool $executarAntes = false): void
    {
        $this->falhas[$operacao] = ['erro' => $erro, 'executarAntes' => $executarAntes];
    }

    // ---- ContaAzulInterface ------------------------------------------------------------------

    public function contaConectada(): ContaConectada
    {
        return $this->operar(__FUNCTION__, fn () => $this->empresa);
    }

    public function contasFinanceiras(int $pagina = 1, int $tamanhoPagina = 100, bool $apenasAtivas = true): Pagina
    {
        return $this->operar(__FUNCTION__, fn () => $this->paginar(array_values($this->contas), $pagina, $tamanhoPagina));
    }

    public function saldoAtual(string $contaFinanceiraId): string
    {
        return $this->operar(__FUNCTION__, fn () => $this->saldos[$contaFinanceiraId] ?? throw new NotFoundException('Conta financeira inexistente.', 404));
    }

    public function categorias(?string $tipo = null, ?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100, bool $apenasFilhos = false): Pagina
    {
        return $this->operar(__FUNCTION__, function () use ($tipo, $busca, $pagina, $tamanhoPagina) {
            $itens = array_filter($this->categorias, static fn (Categoria $c) => ($tipo === null || $c->tipo === $tipo)
                && ($busca === null || str_contains(mb_strtolower($c->nome), mb_strtolower($busca))));

            return $this->paginar(array_values($itens), $pagina, $tamanhoPagina);
        });
    }

    public function centrosDeCusto(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100): Pagina
    {
        return $this->operar(__FUNCTION__, function () use ($busca, $pagina, $tamanhoPagina) {
            $itens = array_filter($this->centros, static fn (CentroCusto $c) => $busca === null || str_contains(mb_strtolower($c->nome), mb_strtolower($busca)));

            return $this->paginar(array_values($itens), $pagina, $tamanhoPagina);
        });
    }

    public function criarCentroDeCusto(string $nome, ?string $codigo = null): CentroCusto
    {
        return $this->operar(__FUNCTION__, function () use ($nome, $codigo) {
            $id = $this->novoId('centro');

            return $this->centros[$id] = new CentroCusto($id, $nome, $codigo, true);
        });
    }

    public function pessoasPorDocumento(string $documento): array
    {
        $digitos = (string) preg_replace('/\D/', '', $documento);

        return $this->operar(__FUNCTION__, fn () => array_values(array_filter($this->pessoas, static fn (Pessoa $p) => $p->documento === $digitos)));
    }

    public function pessoas(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100): Pagina
    {
        return $this->operar(__FUNCTION__, function () use ($busca, $pagina, $tamanhoPagina) {
            $itens = array_filter($this->pessoas, static fn (Pessoa $p) => $busca === null
                || str_contains(mb_strtolower($p->nome), mb_strtolower($busca)) || $p->documento === preg_replace('/\D/', '', $busca));

            return $this->paginar(array_values($itens), $pagina, $tamanhoPagina);
        });
    }

    public function criarPessoa(NovaPessoa $pessoa): Pessoa
    {
        return $this->operar(__FUNCTION__, function () use ($pessoa) {
            $dados = $pessoa->toArray();
            $id = $this->novoId('pessoa');

            return $this->pessoas[$id] = new Pessoa($id, $dados['nome'], $dados['cnpj'] ?? $dados['cpf'] ?? null, array_column($dados['perfis'], 'tipo_perfil'), true);
        });
    }

    public function criarLancamento(NovoLancamento $lancamento): LancamentoCriado
    {
        return $this->operar(__FUNCTION__, function () use ($lancamento) {
            $this->exigir($this->contas, $lancamento->contaFinanceiraId, 'Conta financeira inexistente');
            $this->exigir($this->pessoas, $lancamento->pessoaId, $lancamento->tipo === TipoLancamento::RECEITA ? 'Cliente inexistente' : 'Fornecedor inexistente');
            foreach ($lancamento->rateio as $rateio) {
                $this->exigir($this->categorias, $rateio->categoriaId, 'Categoria inexistente');
                foreach ($rateio->centrosCusto as $centro) {
                    $this->exigir($this->centros, $centro->centroCustoId, 'Centro de custo inexistente');
                }
            }

            $id = $this->novoId('lancamento');
            $criadas = [];
            foreach ($lancamento->parcelas as $indice => $parcela) {
                $this->exigir($this->contas, $parcela->contaFinanceiraId, 'Conta financeira inexistente');
                $parcelaId = $this->novoId('parcela');
                $this->parcelas[$parcelaId] = [
                    'lancamentoId' => $id,
                    'versao' => 1,
                    'centavos' => $parcela->centavos,
                    'vencimento' => \DateTimeImmutable::createFromInterface($parcela->vencimento),
                    'descricao' => $parcela->descricao,
                    'contaId' => $parcela->contaFinanceiraId,
                    'perdaCentavos' => 0,
                    'baixas' => [],
                ];
                $criadas[] = new ParcelaCriada($parcelaId, 1, $indice + 1, 'EM_ABERTO', \DateTimeImmutable::createFromInterface($parcela->vencimento));
            }
            $this->lancamentos[$id] = ['lancamento' => $lancamento, 'parcelas' => array_column($criadas, 'id'), 'alteradoEm' => ($this->agora)()];

            return new LancamentoCriado($id, 1, $lancamento->referenciaExterna, $criadas);
        });
    }

    public function parcela(string $parcelaId): Parcela
    {
        return $this->operar(__FUNCTION__, fn () => $this->montarParcela($parcelaId));
    }

    public function alterarParcela(string $parcelaId, AlteracaoParcela $alteracao): Parcela
    {
        return $this->operar(__FUNCTION__, function () use ($parcelaId, $alteracao) {
            $dados = $this->parcelas[$parcelaId] ?? throw new NotFoundException('Parcela inexistente.', 404);
            if ($alteracao->versao !== $dados['versao']) {
                throw new ValidationException('Versão desatualizada da parcela.', 400);
            }
            if ($alteracao->isPerda()) {
                $dados['perdaCentavos'] = (int) $alteracao->perdaCentavos;
                ++$dados['versao'];
                $this->parcelas[$parcelaId] = $dados;
                $this->tocar($dados['lancamentoId']);

                return $this->montarParcela($parcelaId);
            }
            $dados['centavos'] = (int) $alteracao->centavos;
            if ($alteracao->vencimento !== null) {
                $dados['vencimento'] = \DateTimeImmutable::createFromInterface($alteracao->vencimento);
            }
            if ($alteracao->descricao !== null) {
                $dados['descricao'] = $alteracao->descricao;
            }
            if ($alteracao->contaFinanceiraId !== null) {
                $this->exigir($this->contas, $alteracao->contaFinanceiraId, 'Conta financeira inexistente');
                $dados['contaId'] = $alteracao->contaFinanceiraId;
            }
            ++$dados['versao'];
            $this->parcelas[$parcelaId] = $dados;
            $this->tocar($dados['lancamentoId']);

            return $this->montarParcela($parcelaId);
        });
    }

    public function baixar(string $parcelaId, NovaBaixa $baixa): Baixa
    {
        return $this->operar(__FUNCTION__, function () use ($parcelaId, $baixa) {
            $dados = $this->parcelas[$parcelaId] ?? throw new NotFoundException('Parcela inexistente.', 404);
            $this->exigir($this->contas, $baixa->contaFinanceiraId, 'Conta financeira inexistente');
            $id = $this->novoId('baixa');
            $this->baixas[$id] = ['parcelaId' => $parcelaId, 'baixa' => $baixa];
            $this->parcelas[$parcelaId]['baixas'][] = $id;
            ++$this->parcelas[$parcelaId]['versao'];
            $this->tocar($dados['lancamentoId']);

            return new Baixa($id, 1, \DateTimeImmutable::createFromInterface($baixa->dataPagamento), Valor::decimal($baixa->centavos), $baixa->metodoPagamento?->value, $baixa->nsu);
        });
    }

    public function excluirBaixa(string $baixaId): void
    {
        $this->operar(__FUNCTION__, function () use ($baixaId) {
            $registro = $this->baixas[$baixaId] ?? throw new NotFoundException('Baixa inexistente.', 404);
            $parcelaId = $registro['parcelaId'];
            $this->parcelas[$parcelaId]['baixas'] = array_values(array_diff($this->parcelas[$parcelaId]['baixas'], [$baixaId]));
            ++$this->parcelas[$parcelaId]['versao'];
            unset($this->baixas[$baixaId]);
            $this->tocar($this->parcelas[$parcelaId]['lancamentoId']);

            return null;
        });
    }

    public function buscarParcelas(TipoLancamento $tipo, FiltroParcelas $filtro): Pagina
    {
        return $this->operar(__FUNCTION__, function () use ($tipo, $filtro) {
            $itens = [];
            foreach ($this->parcelas as $id => $dados) {
                $lancamento = $this->lancamentos[$dados['lancamentoId']]['lancamento'];
                $dia = $dados['vencimento']->format('Y-m-d');
                if ($lancamento->tipo !== $tipo || $dia < $filtro->vencimentoDe->format('Y-m-d') || $dia > $filtro->vencimentoAte->format('Y-m-d')) {
                    continue;
                }
                $parcela = $this->montarParcela($id);
                $itens[] = new ParcelaResumo(
                    $id,
                    $parcela->descricao,
                    $parcela->vencimento,
                    \DateTimeImmutable::createFromInterface($lancamento->competencia),
                    $parcela->isQuitada() ? ($tipo === TipoLancamento::RECEITA ? 'RECEBIDO' : 'PAGO') : 'EM_ABERTO',
                    $parcela->valorBruto,
                    $parcela->valorPago,
                    $parcela->naoPago,
                    $lancamento->pessoaId,
                    $this->pessoas[$lancamento->pessoaId]->nome ?? null,
                    array_map(fn ($r) => $this->categorias[$r->categoriaId]->nome ?? $r->categoriaId, $lancamento->rateio),
                    [],
                );
            }

            return $this->paginar($itens, $filtro->pagina, $filtro->tamanhoPagina);
        });
    }

    public function alteracoes(\DateTimeInterface $de, \DateTimeInterface $ate, int $pagina = 1, int $tamanhoPagina = 100): Pagina
    {
        return $this->operar(__FUNCTION__, function () use ($de, $ate, $pagina, $tamanhoPagina) {
            $ids = [];
            foreach ($this->lancamentos as $id => $registro) {
                if ($registro['alteradoEm'] >= $de && $registro['alteradoEm'] <= $ate) {
                    $ids[] = (string) $id;
                }
            }

            return $this->paginar($ids, $pagina, $tamanhoPagina);
        });
    }

    // ---- interno --------------------------------------------------------------------------------

    private function montarParcela(string $parcelaId): Parcela
    {
        $dados = $this->parcelas[$parcelaId] ?? throw new NotFoundException('Parcela inexistente.', 404);
        $lancamento = $this->lancamentos[$dados['lancamentoId']]['lancamento'];
        $baixas = [];
        $pago = 0;
        foreach ($dados['baixas'] as $baixaId) {
            $registro = $this->baixas[$baixaId]['baixa'];
            $pago += $registro->centavos;
            $baixas[] = new Baixa($baixaId, 1, \DateTimeImmutable::createFromInterface($registro->dataPagamento), Valor::decimal($registro->centavos), $registro->metodoPagamento?->value, $registro->nsu);
        }
        $aberto = max(0, $dados['centavos'] - $pago - $dados['perdaCentavos']);
        $status = match (true) {
            $dados['perdaCentavos'] > 0 && $aberto === 0 => Parcela::STATUS_PERDIDO,
            $aberto === 0 => Parcela::STATUS_QUITADO,
            $pago > 0 => Parcela::STATUS_PARCIAL,
            default => Parcela::STATUS_PENDENTE,
        };

        return new Parcela(
            $parcelaId,
            $dados['versao'],
            $status,
            $dados['descricao'],
            $dados['vencimento'],
            Valor::decimal($dados['centavos']),
            Valor::decimal($pago),
            Valor::decimal($aberto),
            $dados['contaId'],
            null,
            false,
            $dados['lancamentoId'],
            $lancamento->tipo->value,
            $lancamento->referenciaExterna,
            $baixas,
        );
    }

    /**
     * @template T
     * @param \Closure(): T $operacao
     * @return T
     */
    private function operar(string $nome, \Closure $operacao): mixed
    {
        $this->chamadas[] = $nome;
        $falha = $this->falhas[$nome] ?? null;
        if ($falha === null) {
            return $operacao();
        }
        unset($this->falhas[$nome]);
        if ($falha['executarAntes']) {
            $operacao();
        }

        throw $falha['erro'];
    }

    /** @param array<string, mixed> $colecao */
    private function exigir(array $colecao, string $id, string $mensagem): void
    {
        if (!isset($colecao[$id])) {
            throw new ValidationException('Conta Azul respondeu 400: ' . $mensagem . '.', 400, json_encode(['error' => $mensagem]) ?: '');
        }
    }

    private function tocar(string $lancamentoId): void
    {
        if (isset($this->lancamentos[$lancamentoId])) {
            $this->lancamentos[$lancamentoId]['alteradoEm'] = ($this->agora)();
        }
    }

    /**
     * @template T
     * @param list<T> $itens
     * @return Pagina<T>
     */
    private function paginar(array $itens, int $pagina, int $tamanhoPagina): Pagina
    {
        return new Pagina(array_values(array_slice($itens, ($pagina - 1) * $tamanhoPagina, $tamanhoPagina)), count($itens), $pagina, $tamanhoPagina);
    }

    private function novoId(string $prefixo): string
    {
        return sprintf('%s-%04d', $prefixo, ++$this->sequencia);
    }
}
