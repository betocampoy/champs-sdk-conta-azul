# Referência das classes

Tudo o que é público e estável no SDK. Namespace raiz: `BetoCampoy\Champs\ContaAzulSdk`.
Dinheiro entra sempre como **string decimal com ponto e até 2 casas** (`'99.90'`) e sai em string com
2 casas (`'99.90'`). Datas entram como `\DateTimeInterface` (só a data é usada) e saem como
`\DateTimeImmutable`.

## Autenticação (`Auth\`)

### `ContaAzulOAuth`

Uma instância por sistema (um app do Conta Azul serve a todas as empresas).

| Método | O que faz | Lança |
|---|---|---|
| `__construct(string $clientId, string $clientSecret, string $redirectUri, ?HttpClientAdapterInterface $http = null, float $timeout = 30.0)` | Credencial vazia não quebra aqui | — |
| `isConfigurado(): bool` | As 3 credenciais estão preenchidas? | — |
| `static novoState(): string` | 48 caracteres aleatórios para o `state` | — |
| `urlAutorizacao(string $state): string` | URL do Conta Azul para o usuário autorizar | `CredenciaisInvalidasException` (não configurado) |
| `trocarCodigo(string $code): Tokens` | Troca o `code` do callback (3 minutos, uso único) | `ReautorizacaoNecessariaException` (code inválido/vencido), `CredenciaisInvalidasException`, `TransportException` |
| `renovar(string $refreshToken): Tokens` | Renova; devolve refresh token NOVO. Use via `TokenManager`, nunca direto | idem |
| `revogar(string $accessToken, string $idEmpresa): void` | Desconecta a empresa. Idempotente | `ApiException`, `TransportException` |

### `Tokens`

`accessToken`, `refreshToken`, `expiresAt` (unix), `obtidoEm` (unix). `toArray()`/`fromArray()` para
persistir (cifrado). `isValid(int $agora)` com folga de 60 s. `print_r`/`var_dump` mascaram os tokens.

### `TokenManager`

`new TokenManager(ContaAzulOAuth $oauth, TokenStoreInterface $store, string $conexao)`.
`accessToken()` devolve um token válido, renovando sob trava se preciso; `renovarAposRecusa($token)`
é usado pelo client depois de um 401. A aplicação raramente usa direto.

### `Contracts\TokenStoreInterface`

| Método | Contrato |
|---|---|
| `get(string $conexao): ?Tokens` | Leitura sem trava |
| `atualizar(string $conexao, \Closure(?Tokens): Tokens $operacao): Tokens` | Exclusão mútua por conexão; passa o token **relido dentro da trava**; grava o que a closure devolver; exceção = nada gravado |
| `remover(string $conexao): void` | Esquece os tokens |

`InMemoryTokenStore`: testes e comandos de um processo (tem `salvar()` e o contador `$atualizacoes`).
Implementação de produção com banco: [guia, passo 3](guia-integracao-symfony.md#3-tabela-da-conexão-e-token-store).

## Client

### `ContaAzulInterface` / `ContaAzulClient`

`ContaAzulClient::create(ContaAzulOAuth $oauth, TokenStoreInterface $store, string $conexao, ?HttpClientAdapterInterface $http = null, float $timeout = 30.0)`.
Um client = uma conexão. Programe contra `ContaAzulInterface` (o `Testing\FakeContaAzul` também a
implementa).

| Método | Endpoint | Devolve |
|---|---|---|
| `contaConectada()` | `GET /v1/pessoas/conta-conectada` | `ContaConectada` |
| `contasFinanceiras(int $pagina = 1, int $tamanhoPagina = 100, bool $apenasAtivas = true)` | `GET /v1/conta-financeira` | `Pagina<ContaFinanceira>` |
| `saldoAtual(string $contaFinanceiraId)` | `GET /v1/conta-financeira/{id}/saldo-atual` | `string` (pode ser negativo) |
| `categorias(?string $tipo = null, ?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100, bool $apenasFilhos = false)` | `GET /v1/categorias` | `Pagina<Categoria>`; `$tipo`: `RECEITA`/`DESPESA` |
| `centrosDeCusto(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100)` | `GET /v1/centro-de-custo` | `Pagina<CentroCusto>` |
| `criarCentroDeCusto(string $nome, ?string $codigo = null)` | `POST /v1/centro-de-custo` | `CentroCusto` |
| `pessoasPorDocumento(string $documento)` | `GET /v1/pessoas?documentos=` | `list<Pessoa>` (filtrada pelo documento exato) |
| `pessoas(?string $busca = null, int $pagina = 1, int $tamanhoPagina = 100)` | `GET /v1/pessoas` | `Pagina<Pessoa>`; tamanho só 10, 20, 50, 100, 200, 500 ou 1000 |
| `criarPessoa(NovaPessoa $pessoa)` | `POST /v1/pessoas` | `Pessoa` |
| `criarLancamento(NovoLancamento $lancamento)` | `POST /v1/financeiro/contas-a-receber` ou `contas-a-pagar` | `LancamentoCriado` |
| `parcela(string $parcelaId)` | `GET /v1/financeiro/eventos-financeiros/parcelas/{id}` | `Parcela` |
| `alterarParcela(string $parcelaId, AlteracaoParcela $alteracao)` | `PATCH .../parcelas/{id}` | `Parcela` |
| `baixar(string $parcelaId, NovaBaixa $baixa)` | `POST .../parcelas/{id}/baixa` | `Baixa` |
| `excluirBaixa(string $baixaId)` | `DELETE .../parcelas/baixa/{id}` | — |
| `buscarParcelas(TipoLancamento $tipo, FiltroParcelas $filtro)` | `GET .../contas-a-receber/buscar` ou `contas-a-pagar/buscar` | `Pagina<ParcelaResumo>` |
| `alteracoes(\DateTimeInterface $de, \DateTimeInterface $ate, int $pagina = 1, int $tamanhoPagina = 100)` | `GET .../eventos-financeiros/alteracoes` | `Pagina<string>` (ids de lançamento) |

Comportamento comum: 401 renova o token uma vez e repete; nada mais é repetido (nem 429, nem POST
depois de falha de rede).

## Objetos de envio (`Dto\`)

### `NovoLancamento`

```php
new NovoLancamento(
    TipoLancamento $tipo,            // RECEITA = conta a receber; DESPESA = conta a pagar
    string $descricao,
    \DateTimeInterface $competencia,
    string $contaFinanceiraId,
    string $pessoaId,                // cliente (receita) ou fornecedor (despesa)
    array $rateio,                   // list<Rateio>, categoria sem repetição
    array $parcelas,                 // list<NovaParcela>, somando o total do rateio
    ?string $observacao = null,
    ?string $referenciaExterna = null,
)
NovoLancamento::aVista($tipo, $descricao, $competencia, $vencimento, $contaFinanceiraId, $pessoaId, $rateio,
    ?MetodoPagamento $metodoPagamento = null, ?string $observacao = null, ?string $referenciaExterna = null, ?string $nota = null)
```

`aVista()` agrupa categorias repetidas e cria uma parcela com o total. `valor()` devolve o total.
Recusa (`\InvalidArgumentException`): descrição vazia, sem rateio/parcela, categoria repetida,
parcelas ≠ rateio.

### `Rateio` e `RateioCentroCusto`

`new Rateio(string $categoriaId, string $valor, list<RateioCentroCusto> $centrosCusto = [])`;
`Rateio::comCentro($categoriaId, $valor, ?$centroCustoId)` (categoria inteira num centro);
`Rateio::agrupar(list<Rateio>)` soma por categoria e, dentro dela, por centro.
`new RateioCentroCusto(string $centroCustoId, string $valor)`. Recusa: valor ≤ 0, centro repetido,
soma dos centros maior que a categoria.

### `NovaParcela`

`new NovaParcela(string $descricao, \DateTimeInterface $vencimento, string $contaFinanceiraId, string $valorBruto, ?MetodoPagamento $metodoPagamento = null, ?string $nota = null)`.
Nasce em aberto (a API não cria parcela paga).

### `NovaBaixa`

`new NovaBaixa(\DateTimeInterface $dataPagamento, string $contaFinanceiraId, string $valorBruto, ?MetodoPagamento $metodoPagamento = null, string $juros = '0', string $multa = '0', string $desconto = '0', string $taxa = '0', ?string $observacao = null, ?string $nsu = null)`.
`$valorBruto` = valor da parcela quitado, **sem** juros e multa. `$nsu`: referência livre (nosso
número, endToEndId). Baixa parcial: `$valorBruto` menor que a parcela.

### `AlteracaoParcela`

| Construção | Corpo enviado |
|---|---|
| `new AlteracaoParcela(int $versao, string $valorBruto, ?vencimento, ?descricao, ?nota, ?MetodoPagamento, ?contaFinanceiraId)` | `versao`, `composicao_valor.valor_bruto` e o que mudou |
| `AlteracaoParcela::novoVencimento(Parcela $parcela, \DateTimeInterface $vencimento)` | mantém versão e valor da parcela lida |
| `AlteracaoParcela::perda(int $versao, \DateTimeInterface $data, string $valor)` | só `versao` + `perda` (a API recusa perda com outros campos) |

### `NovaPessoa`

`NovaPessoa::comDocumento(string $nome, string $cpfOuCnpj, TipoPerfil ...$perfis)` (tipo físico/jurídico
pelo tamanho do documento) ou `new NovaPessoa($nome, TipoPessoa $tipo, list<TipoPerfil> $perfis, ?documento, ?email, ?observacao)`.

### `FiltroParcelas`

`new FiltroParcelas(\DateTimeInterface $vencimentoDe, \DateTimeInterface $vencimentoAte, int $pagina = 1, int $tamanhoPagina = 50, list<string> $status = [], ?competenciaDe, ?competenciaAte, ?pagamentoDe, ?pagamentoAte, ?string $descricao = null, list<string> $contasFinanceiras = [], list<string> $categorias = [], list<string> $centrosCusto = [])`.
Período de vencimento obrigatório. `$status`: `EM_ABERTO`, `RECEBIDO`, `ATRASADO`, `RECEBIDO_PARCIAL`,
`PERDIDO`, `RENEGOCIADO`.

## Objetos de resposta (`Dto\`)

| Classe | Campos |
|---|---|
| `ContaConectada` | `idEmpresa`, `razaoSocial`, `nomeFantasia`, `documento`, `email`; `nome()` |
| `ContaFinanceira` | `id`, `nome`, `tipo`, `banco`, `agencia`, `numero`, `ativo`, `padrao`; `aceitaContaAPagar()` |
| `Categoria` | `id`, `nome`, `tipo` (`RECEITA`/`DESPESA`), `categoriaPai`, `entradaDre` |
| `CentroCusto` | `id`, `nome`, `codigo`, `ativo` |
| `Pessoa` | `id`, `nome`, `documento` (só dígitos), `perfis` (`list<string>`), `ativo` |
| `LancamentoCriado` | `id`, `versao`, `referenciaExterna`, `parcelas` (`list<ParcelaCriada>`); `parcela()` = a primeira |
| `ParcelaCriada` | `id`, `versao`, `indice`, `status`, `vencimento` |
| `Parcela` | `id`, `versao`, `status`, `descricao`, `vencimento`, `valorBruto`, `valorPago`, `naoPago`, `contaFinanceiraId`, `metodoPagamento`, `conciliado`, `eventoId`, `eventoTipo`, `codigoReferencia` (= `referencia_externa`), `baixas` (`list<Baixa>`); `isQuitada()`, `isEmAberto()` |
| `Baixa` | `id`, `versao`, `dataPagamento`, `valorBruto`, `metodoPagamento`, `nsu` |
| `ParcelaResumo` | `id`, `descricao`, `vencimento`, `competencia`, `status`, `total` (com juros/multa), `pago`, `naoPago`, `pessoaId`, `pessoaNome`, `categorias`, `centrosCusto` (nomes) |
| `Pagina<T>` | `itens`, `total`, `pagina`, `tamanhoPagina`; `temProxima()` |

Leitura tolerante: campo ausente ou de tipo inesperado vira `null`, nunca erro.

## Enums (`Enum\`)

- `TipoLancamento`: `RECEITA`, `DESPESA`.
- `MetodoPagamento`: `DINHEIRO`, `CHEQUE`, `BOLETO_BANCARIO`, `PIX_PAGAMENTO_INSTANTANEO`,
  `PIX_COBRANCA`, `TRANSFERENCIA_BANCARIA`, `DEPOSITO_BANCARIO`, `CARTAO_CREDITO`,
  `CARTAO_CREDITO_VIA_LINK`, `CARTAO_DEBITO`, `DEBITO_AUTOMATICO`, `CARTEIRA_DIGITAL`, `CASHBACK`,
  `CREDITO_LOJA`, `CREDITO_VIRTUAL`, `OUTRO`. Na baixa, `PIX_COBRANCA` e `DEBITO_AUTOMATICO` podem
  não ser aceitos.
- `TipoPessoa`: `FISICA`, `JURIDICA`, `ESTRANGEIRA`; `doDocumento(string)`.
- `TipoPerfil`: `CLIENTE`, `FORNECEDOR`, `TRANSPORTADORA`.

## Exceções (`Exceptions\`)

Todas estendem `ContaAzulException`. O que fazer com cada uma:

| Exceção | Quando | O que a aplicação faz | O pedido foi processado? |
|---|---|---|---|
| `ValidationException` (400/422) | Dados recusados ("Categoria inexistente", "Rateio diferente do valor") | Marca erro com a mensagem; não repete | Não |
| `NotFoundException` (404) | Id que não existe na empresa | Erro; confira o de-para | Não |
| `RateLimitException` (429) | Passou de 600/min ou 10/s | `getRetryAfter()`; para a conexão até a próxima rodada | Não |
| `AuthenticationException` (401) | Token recusado mesmo depois de renovar | Trate como conexão caída | Não |
| `ApiException` (outros) | 5xx (`isErroDoServidor()`) ou resposta inesperada | 5xx em criação: **verificar** antes de repetir | **Talvez** (5xx) |
| `TransportException` | Rede, timeout, DNS, TLS | Em criação: **verificar** antes de repetir | **Talvez** |
| `ReautorizacaoNecessariaException` | Acesso revogado, refresh token inválido, conexão nunca autorizada (`getMotivo()`) | Conexão em "reautorizar"; avisa o administrador | Não |
| `CredenciaisInvalidasException` | `client_id`/`client_secret` errado ou vazio | Alerta de configuração do sistema (vale para todas as conexões) | Não |

`ApiException::getHttpStatus()` e `getResponseBody()` ajudam no log. Mensagens nunca trazem token.

## Envio sem duplicar (`Envio\`)

Desde a v0.2.0. Passo a passo em [`guia-integracao-symfony.md`](guia-integracao-symfony.md) §7.

### `SituacaoEnvio` (enum, valores em minúsculas)

`PENDENTE`, `ENVIANDO` (gravado antes do POST), `LANCADO`, `BAIXADO`, `BLOQUEADO` (a aplicação não
consegue montar, ex. falta de-para; o Orquestrador nunca põe), `ERRO` (4xx), `VERIFICAR` (pode ter
sido criado), `PERDIDO` (cancelado: perda lá), `ACAO_MANUAL` (duplicata ou apagado lá).
`exigeConferencia()`: ENVIANDO ou VERIFICAR.

### `RegistroEnvioInterface` (a aplicação implementa)

- `getReferenciaExterna()`, `getSituacao()`, `getLancamentoId()`, `getParcelaId()`, `getBaixaId()`,
  `getUltimoEnvioEm()`.
- `marcarEnviando(\DateTimeImmutable $em)`: situação ENVIANDO e a hora.
- `registrarRemoto(?$lancamentoId, ?$parcelaId, ?$baixaId)`: ids do Conta Azul (`$baixaId` null depois
  de excluir a baixa).
- `mudarSituacao(SituacaoEnvio $situacao, ?string $erro = null)`: `$erro` null limpa o último erro.

### `GravadorEnvioInterface` (a aplicação implementa)

`gravar(RegistroEnvioInterface $registro)`: grava na hora (ex. `flush()`). Chamado depois de cada
mudança, inclusive entre `marcarEnviando()` e o POST.

### `Orquestrador`

`new Orquestrador(ContaAzulInterface $conta, GravadorEnvioInterface $gravador, int $carenciaSegundos = 600, ?\Closure $agora = null)`.
Todos devolvem a `SituacaoEnvio` em que o registro ficou.

| Método | Notas |
|---|---|
| `lancar(RegistroEnvioInterface, NovoLancamento)` | A `referenciaExterna` do lançamento tem de ser a do registro (`\InvalidArgumentException`). Já tem parcela, ACAO_MANUAL ou PERDIDO → não faz nada |
| `verificar(RegistroEnvioInterface, CriterioBusca)` | Busca pelo vencimento (todas as páginas), filtra pelo valor e lê cada candidata para comparar o `codigoReferencia` |
| `baixar(RegistroEnvioInterface, NovaBaixa)` | Sem parcela → `\LogicException`. Parcela com baixa lá → só registra. Parcela como perda → ACAO_MANUAL |
| `alterar(RegistroEnvioInterface, \Closure(Parcela): ?AlteracaoParcela)` | A situação final segue a parcela devolvida (BAIXADO, LANCADO, PERDIDO) |
| `cancelar(RegistroEnvioInterface, \DateTimeInterface $data, ?CriterioBusca)` | Envio incerto sem critério → `\LogicException` |

Exceções que sobem (o registro volta para onde estava, com o motivo): `RateLimitException`,
`AuthenticationException`, `ReautorizacaoNecessariaException`, `CredenciaisInvalidasException`.
Rede e 5xx: no `lancar()` viram VERIFICAR; nos outros, o registro fica como estava, com o erro (a
próxima chamada lê a parcela de novo).

### `CriterioBusca`

`new CriterioBusca(TipoLancamento $tipo, \DateTimeImmutable $vencimento, int $centavos)` ou
`CriterioBusca::doLancamento(NovoLancamento)` (a primeira parcela).

## Utilitários (`Support\`)

- `SugestaoDePara::sugerir(string $nomeLocal, array<id, nome> $opcoes): ?string`: nome igual
  (ignorando caixa, acento e pontuação) ou o único que contém o outro; empate = `null`.
- `Paginacao::todos(\Closure(int $pagina): Pagina $buscar, int $maximoPaginas = 100): \Generator`.
- `Valor::centavos()`, `Valor::decimal()`: as conversões que os DTOs usam.

## Testes (`Testing\`)

`FakeContaAzul`: `ContaAzulInterface` em memória.

- Preparar: `adicionarConta($nome, $tipo = 'CONTA_CORRENTE', $saldo = '0.00')`,
  `adicionarCategoria($nome, $tipo = 'RECEITA')`, `adicionarCentroDeCusto($nome)`,
  `adicionarPessoa($nome, ?$documento, ...$perfis)` → devolvem o id.
- Conferir: `$lancamentos`, `$parcelas`, `$baixas`, `$pessoas`, `$chamadas` (nomes das operações, em
  ordem).
- Falhar: `falharNaProxima(string $operacao, \Throwable $erro, bool $executarAntes = false)`. Com
  `$executarAntes`, a operação acontece e a resposta "se perde".
- Valida como a API: ids inexistentes → `ValidationException`; `versao` desatualizada no
  `alterarParcela()` → `ValidationException`.

`RegistroEnvioEmMemoria`: `RegistroEnvioInterface` e `GravadorEnvioInterface` ao mesmo tempo, com
propriedades públicas (`$situacao`, `$parcelaId`, `$erro`, `$tentativas`...) e `$gravadas` (a situação
em cada gravação, para conferir que ENVIANDO foi gravado antes do POST).
