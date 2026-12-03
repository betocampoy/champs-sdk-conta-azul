<?php

declare(strict_types=1);

namespace BetoCampoy\Champs\ContaAzulSdk;

use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;
use BetoCampoy\Champs\ContaAzulSdk\Auth\TokenManager;
use BetoCampoy\Champs\ContaAzulSdk\Contracts\HttpClientAdapterInterface;
use BetoCampoy\Champs\ContaAzulSdk\Contracts\TokenStoreInterface;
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
use BetoCampoy\Champs\ContaAzulSdk\Http\ResponseErrors;
use BetoCampoy\Champs\ContaAzulSdk\Http\SymfonyHttpClientAdapter;
use BetoCampoy\Champs\ContaAzulSdk\Support\Read;

/**
 * Client da API do Conta Azul (https://api-v2.contaazul.com/v1) para UMA conexão.
 *
 * ```php
 * $oauth = new ContaAzulOAuth($clientId, $clientSecret, $redirectUri);
 * $conta = ContaAzulClient::create($oauth, $meuTokenStore, 'conexao-42');
 * $criado = $conta->criarLancamento(NovoLancamento::aVista(...));
 * $conta->baixar($criado->parcela()->id, new NovaBaixa(...));
 * ```
 *
 * Um 401 numa chamada renova o token uma vez e repete (o token pode ter sido invalidado antes de
 * expirar). O 429 não é repetido aqui: sobe com o `Retry-After` para a aplicação decidir.
 */
final class ContaAzulClient implements ContaAzulInterface
{
    public const BASE_URL = 'https://api-v2.contaazul.com';

    public function __construct(
        private readonly TokenManager $tokens,
        private readonly HttpClientAdapterInterface $http,
        private readonly float $timeout = 30.0,
        private readonly string $baseUrl = self::BASE_URL,
    ) {}

    /** O store guarda os tokens da conexão `$conexao` (o id dela na sua aplicação). */
    public static function create(
        ContaAzulOAuth $oauth,
        TokenStoreInterface $tokenStore,
        string $conexao,
        ?HttpClientAdapterInterface $http = null,
        float $timeout = 30.0,
    ): self {
        return new self(new TokenManager($oauth, $tokenStore, $conexao), $http ?? new SymfonyHttpClientAdapter(), $timeout);
    }

    public function contaConectada(): ContaConectada
    {
        return ContaConectada::fromArray($this->get('/v1/pessoas/conta-conectada'));
    }

    public function contasFinanceiras(int $pagina = 1, int $tamanhoPagina = 100, bool $apenasAtivas = true): Pagina
    {
        $data = $this->get('/v1/conta-financeira', ['pagina' => $pagina, 'tamanho_pagina' => $tamanhoPagina, 'apenas_ativo' => $apenasAtivas]);

        return $this->pagina($data, ContaFinanceira::fromArray(...), $pagina, $tamanhoPagina);
    }

    public function saldoAtual(string $contaFinanceiraId): string
    {
        $data = $this->get('/v1/conta-financeira/' . rawurlencode($contaFinanceiraId) . '/saldo-atual');

        return Read::decimal($data, 'saldo_atual') ?? throw new ApiException('Conta Azul não devolveu o saldo_atual.', 200);
    }

    public function categorias(?string $tipo = null, ?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100, bool $apenasFilhos = false): Pagina
    {
        $data = $this->get('/v1/categorias', [
            'pagina' => $pagina,
            'tamanho_pagina' => $tamanhoPagina,
            'permite_apenas_filhos' => $apenasFilhos,
            'apenas_filhos' => $apenasFilhos ? true : null,
            'tipo' => $tipo,
            'busca' => $busca,
        ]);

        return $this->pagina($data, Categoria::fromArray(...), $pagina, $tamanhoPagina);
    }

    public function centrosDeCusto(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100): Pagina
    {
        $data = $this->get('/v1/centro-de-custo', ['pagina' => $pagina, 'tamanho_pagina' => $tamanhoPagina, 'busca' => $busca]);

        return $this->pagina($data, CentroCusto::fromArray(...), $pagina, $tamanhoPagina);
    }

    public function criarCentroDeCusto(string $nome, ?string $codigo = null): CentroCusto
    {
        if (trim($nome) === '') {
            throw new \InvalidArgumentException('Nome do centro de custo é obrigatório.');
        }
        $corpo = ['nome' => trim($nome)];
        if ($codigo !== null && $codigo !== '') {
            $corpo['codigo'] = $codigo;
        }

        return CentroCusto::fromArray($this->send('POST', '/v1/centro-de-custo', json: $corpo));
    }

    public function pessoasPorDocumento(string $documento): array
    {
        $digitos = (string) preg_replace('/\D/', '', $documento);
        if (!in_array(strlen($digitos), [11, 14], true)) {
            throw new \InvalidArgumentException('Documento deve ser CPF (11 dígitos) ou CNPJ (14).');
        }
        $data = $this->get('/v1/pessoas', ['documentos' => $digitos, 'pagina' => 1, 'tamanho_pagina' => 10]);

        // O filtro é do Conta Azul; a conferência aqui evita casar com outra pessoa se ele ignorar o filtro.
        return array_values(array_filter(
            $this->pagina($data, Pessoa::fromArray(...), 1, 10)->itens,
            static fn (Pessoa $p) => $p->documento === $digitos,
        ));
    }

    /**
     * Visto na conta de desenvolvimento em 2026-12-03 (não está na documentação): /v1/pessoas só
     * aceita estes tamanhos de página; outro valor é 400.
     */
    public const TAMANHOS_PAGINA_PESSOAS = [10, 20, 50, 100, 200, 500, 1000];

    public function pessoas(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100): Pagina
    {
        if (!in_array($tamanhoPagina, self::TAMANHOS_PAGINA_PESSOAS, true)) {
            throw new \InvalidArgumentException('Tamanho de página de pessoas deve ser um destes: ' . implode(', ', self::TAMANHOS_PAGINA_PESSOAS) . '.');
        }
        $data = $this->get('/v1/pessoas', ['busca' => $busca, 'pagina' => $pagina, 'tamanho_pagina' => $tamanhoPagina]);

        return $this->pagina($data, Pessoa::fromArray(...), $pagina, $tamanhoPagina);
    }

    public function criarPessoa(NovaPessoa $pessoa): Pessoa
    {
        return Pessoa::fromArray($this->send('POST', '/v1/pessoas', json: $pessoa->toArray()));
    }

    public function criarLancamento(NovoLancamento $lancamento): LancamentoCriado
    {
        $criado = LancamentoCriado::fromArray($this->send('POST', '/v1/financeiro/' . $lancamento->tipo->caminho(), json: $lancamento->toArray()));
        if ($criado->id === '') {
            throw new ApiException('Conta Azul não devolveu o id do lançamento criado.', 201);
        }

        return $criado;
    }

    public function parcela(string $parcelaId): Parcela
    {
        return Parcela::fromArray($this->get('/v1/financeiro/eventos-financeiros/parcelas/' . rawurlencode($parcelaId)));
    }

    public function alterarParcela(string $parcelaId, AlteracaoParcela $alteracao): Parcela
    {
        return Parcela::fromArray($this->send('PATCH', '/v1/financeiro/eventos-financeiros/parcelas/' . rawurlencode($parcelaId), json: $alteracao->toArray()));
    }

    public function baixar(string $parcelaId, NovaBaixa $baixa): Baixa
    {
        $registrada = Baixa::fromArray($this->send('POST', '/v1/financeiro/eventos-financeiros/parcelas/' . rawurlencode($parcelaId) . '/baixa', json: $baixa->toArray()));
        if ($registrada->id === '') {
            throw new ApiException('Conta Azul não devolveu o id da baixa.', 200);
        }

        return $registrada;
    }

    public function excluirBaixa(string $baixaId): void
    {
        $this->send('DELETE', '/v1/financeiro/eventos-financeiros/parcelas/baixa/' . rawurlencode($baixaId));
    }

    public function buscarParcelas(TipoLancamento $tipo, FiltroParcelas $filtro): Pagina
    {
        $data = $this->get('/v1/financeiro/eventos-financeiros/' . $tipo->caminho() . '/buscar', $filtro->toQuery());

        return $this->pagina($data, ParcelaResumo::fromArray(...), $filtro->pagina, $filtro->tamanhoPagina);
    }

    public function alteracoes(\DateTimeInterface $de, \DateTimeInterface $ate, int $pagina = 1, int $tamanhoPagina = 100): Pagina
    {
        $data = $this->get('/v1/financeiro/eventos-financeiros/alteracoes', [
            'data_inicio' => self::horaBrasilia($de),
            'data_fim' => self::horaBrasilia($ate),
            'pagina' => $pagina,
            'tamanho_pagina' => $tamanhoPagina,
        ]);

        return $this->pagina($data, static fn (array $item) => (string) Read::string($item, 'id'), $pagina, $tamanhoPagina);
    }

    /** A API pede ISO 8601 no horário de Brasília (GMT-3). */
    private static function horaBrasilia(\DateTimeInterface $quando): string
    {
        return \DateTimeImmutable::createFromInterface($quando)->setTimezone(new \DateTimeZone('America/Sao_Paulo'))->format('Y-m-d\TH:i:s');
    }

    /**
     * @template T
     * @param array<mixed> $data
     * @param callable(array<mixed>): T $mapper
     * @return Pagina<T>
     */
    private function pagina(array $data, callable $mapper, int $pagina, int $tamanhoPagina): Pagina
    {
        $itens = array_map($mapper, Read::lista($data, 'itens', 'items'));
        $total = Read::int($data, 'itens_totais') ?? Read::int($data, 'totalItems') ?? Read::int($data, 'total') ?? count($itens);

        return new Pagina(array_values($itens), $total, $pagina, $tamanhoPagina);
    }

    /**
     * @param array<string, scalar|list<string>|null> $query
     * @return array<mixed>
     */
    private function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query);
    }

    /**
     * @param array<string, scalar|list<string>|null> $query
     * @return array<mixed>
     */
    private function send(string $method, string $path, array $query = [], mixed $json = null): array
    {
        $url = $this->baseUrl . $path . self::queryString($query);
        $token = $this->tokens->accessToken();
        $response = $this->request($method, $url, $token, $json);

        if ($response['status'] === 401) {
            // Token recusado antes de expirar (ex.: revogado e reautorizado): renova uma vez.
            $token = $this->tokens->renovarAposRecusa($token);
            $response = $this->request($method, $url, $token, $json);
        }

        ResponseErrors::throwIfError($response);

        return ResponseErrors::decode($response);
    }

    /** @return array{status:int, headers:array<string,string|array>, body:string} */
    private function request(string $method, string $url, #[\SensitiveParameter] string $token, mixed $json): array
    {
        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
            'timeout' => $this->timeout,
        ];
        if ($json !== null) {
            $options['json'] = $json;
        }

        return $this->http->request($method, $url, $options);
    }

    /**
     * Lista vira parâmetro repetido (`status=A&status=B`); null some; booleano vira true/false.
     *
     * @param array<string, scalar|list<string>|null> $query
     */
    private static function queryString(array $query): string
    {
        $partes = [];
        foreach ($query as $nome => $valor) {
            if ($valor === null || $valor === '') {
                continue;
            }
            foreach (is_array($valor) ? $valor : [$valor] as $item) {
                $texto = is_bool($item) ? ($item ? 'true' : 'false') : (string) $item;
                $partes[] = rawurlencode((string) $nome) . '=' . rawurlencode($texto);
            }
        }

        return $partes === [] ? '' : '?' . implode('&', $partes);
    }
}
