# betocampoy/champs-sdk-conta-azul

SDK PHP para a [API do Conta Azul](https://developers.contaazul.com/introduction): conectar a empresa
do cliente por OAuth, lançar contas a receber e a pagar, dar baixa e ler catálogos e saldos.

**O que o SDK é:** a comunicação com o Conta Azul e as regras dos contratos dele (rotação do token,
rateio, parcelas, limites). **O que ele não é:** não conhece tenant, unidade, caixa, fatura,
Doctrine nem fila. Isso é da aplicação.

**Fora do escopo (a API não tem):** conciliação bancária ou importação de extrato, transferência entre
contas, excluir ou editar lançamento (só a parcela), registrar boleto emitido por outro banco,
webhooks.

## Documentação

| Documento | Para quê |
|---|---|
| Este README | Visão geral e exemplos rápidos |
| [`docs/guia-integracao-symfony.md`](docs/guia-integracao-symfony.md) | **Comece aqui** para integrar num projeto: app no portal, serviço, token store com trava, rotas de conexão, de-para, envio sem duplicar, rotina, testes e checklist |
| [`docs/referencia.md`](docs/referencia.md) | Todas as classes, métodos, exceções (e o que fazer com cada uma) |
| [`docs/api-conta-azul.md`](docs/api-conta-azul.md) | Comportamento da API: o que a documentação oficial diz e o que foi testado de verdade |
| [`CHANGELOG.md`](CHANGELOG.md) | O que mudou em cada versão |

## Requisitos

- PHP >= 8.2 e `symfony/http-client` ^6.4 ou ^7
- Um app no [Portal do Desenvolvedor](https://developers.contaazul.com/guide) (`client_id`,
  `client_secret` e a URL de redirecionamento cadastrada)

## Instalação

O pacote vem do GitHub, por tag:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/betocampoy/champs-sdk-conta-azul.git" }
  ],
  "require": { "betocampoy/champs-sdk-conta-azul": "^0.2" }
}
```

## Conectar uma empresa (OAuth)

Um app serve a todas as empresas; cada empresa autoriza uma vez e ganha os próprios tokens.

```php
use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;

$oauth = new ContaAzulOAuth($clientId, $clientSecret, 'https://seu.app/conta-azul/callback');

// 1. Botão "Conectar": guarde o state na sessão e redirecione.
$state = ContaAzulOAuth::novoState();
$session->set('conta_azul_state', $state);
return new RedirectResponse($oauth->urlAutorizacao($state));

// 2. Callback: confira o state e troque o code (vale 3 minutos).
if (!hash_equals($session->get('conta_azul_state'), $request->query->get('state'))) { /* recuse */ }
$tokens = $oauth->trocarCodigo($request->query->get('code'));
$meuStore->atualizar((string) $conexao->getId(), fn () => $tokens);
```

### Por que o token store tem trava

O Conta Azul **rotaciona o refresh token**: cada renovação devolve um novo e invalida o anterior. Dois
processos renovando ao mesmo tempo (a rotina e uma tela, por exemplo) gastariam o mesmo refresh
token; um deles falha e a conexão pode se perder, exigindo nova autorização.

Por isso `TokenStoreInterface::atualizar()` executa a renovação com exclusão mútua por conexão. Na
aplicação, implemente com trava de linha no banco e grave cifrado:

```php
final class DoctrineTokenStore implements TokenStoreInterface
{
    public function atualizar(string $conexao, \Closure $operacao): Tokens
    {
        return $this->em->wrapInTransaction(function () use ($conexao, $operacao) {
            $linha = $this->em->find(Conexao::class, $conexao, LockMode::PESSIMISTIC_WRITE);
            $novo = $operacao($linha->tokens($this->cipher));   // relido dentro da trava
            $linha->gravarTokens($novo, $this->cipher);
            return $novo;
        });
    }
    // get() lê sem trava; remover() apaga os tokens.
}
```

Não use cache (PSR-6) como store: o refresh token vale até 2 anos e não pode sumir num
`cache:clear`.

Quando a conexão cai (acesso revogado no Conta Azul, refresh token inválido), qualquer chamada lança
`ReautorizacaoNecessariaException`: mostre "reconectar" para o usuário.

## Lançar e dar baixa

A parcela nasce **em aberto**; a API não deixa criar já paga. Movimento pago é criar e baixar.

```php
use BetoCampoy\Champs\ContaAzulSdk\ContaAzulClient;
use BetoCampoy\Champs\ContaAzulSdk\Dto\{NovoLancamento, NovaBaixa, Rateio};
use BetoCampoy\Champs\ContaAzulSdk\Enum\{MetodoPagamento, TipoLancamento};

$conta = ContaAzulClient::create($oauth, $meuStore, (string) $conexao->getId());

$criado = $conta->criarLancamento(NovoLancamento::aVista(
    TipoLancamento::RECEITA,
    'Emissão balcão',
    competencia: new DateTimeImmutable('2026-12-15'),
    vencimento: new DateTimeImmutable('2026-12-03'),
    contaFinanceiraId: $idContaCaixa,
    pessoaId: $idClienteBalcao,
    rateio: [
        Rateio::comCentro($idCategoriaFrete, '100.00', $idCentroUnidade),
        Rateio::comCentro($idCategoriaEmbalagem, '20.00', $idCentroUnidade),
    ],
    metodoPagamento: MetodoPagamento::DINHEIRO,
    referenciaExterna: 'caixa-123',
));

$conta->baixar($criado->parcela()->id, new NovaBaixa(
    new DateTimeImmutable('2026-12-03'),
    $idContaCaixa,
    '120.00',
    MetodoPagamento::DINHEIRO,
));
```

Valores entram como string decimal com ponto (`'99.90'`) e são somados em centavos. As regras da
API são conferidas antes da chamada: rateio igual ao valor, parcelas somando o total, categoria e
centro de custo sem repetição (`NovoLancamento::aVista()` já agrupa as categorias repetidas).

### Sem duplicar

A API **não tem idempotência**: a mesma `referencia_externa` enviada duas vezes cria dois
lançamentos (testado). Ela volta na leitura da parcela (`$parcela->codigoReferencia`), mas não serve
de filtro de busca. Quem garante é a aplicação:

1. Registre o envio (com uma chave única por lançamento) **antes** do POST, como "enviando".
2. Grave o id do lançamento e da parcela assim que o POST responder.
3. `TransportException` ou 5xx no POST: o lançamento **pode** ter sido criado. Marque como
   "verificar", procure com `buscarParcelas()` (vencimento, valor, descrição) e confirme pelo
   `codigoReferencia` de `parcela($id)` antes de criar de novo. **Nunca repita o POST às cegas.**
4. Criado e não baixado (falha entre as duas chamadas) é estado normal: retome pela baixa.

`Envio\Orquestrador` faz esse fluxo (lançar, conferir, baixar, alterar, cancelar) sobre um registro
que a aplicação implementa (`Envio\RegistroEnvioInterface`); ver o
[guia, §7](docs/guia-integracao-symfony.md#7-enviar-sem-duplicar-o-registro-de-envio-e-o-orquestrador).

O SDK nunca repete um POST. O 401 é a exceção: o token é renovado e a chamada repetida, porque o
pedido foi recusado antes de ser processado.

### Corrigir

- `alterarParcela()`: vencimento, valor, conta, forma de pagamento. Exige a `versao` atual
  (`AlteracaoParcela::novoVencimento($conta->parcela($id), $data)`).
- `excluirBaixa()`: desfaz o pagamento (mexe no saldo da conta no Conta Azul).
- Lançamento cancelado do seu lado: não há DELETE. `AlteracaoParcela::perda($versao, $data, $valor)`
  marca a parcela como PERDIDO (sai do "a receber"). A perda vai **sozinha**: a API recusa perda junto
  com outros campos. Se a parcela tiver baixa, exclua a baixa antes.

## Catálogos (para o de-para)

```php
use BetoCampoy\Champs\ContaAzulSdk\Support\{Paginacao, SugestaoDePara};

$categorias = [];
foreach (Paginacao::todos(fn (int $p) => $conta->categorias('RECEITA', pagina: $p)) as $c) {
    $categorias[$c->id] = $c->nome;
}
$sugerida = SugestaoDePara::sugerir('Emissão CO Ibitinga', $categorias); // id ou null
```

Também: `contasFinanceiras()`, `centrosDeCusto()`, `criarCentroDeCusto()`, `pessoasPorDocumento()`,
`criarPessoa(NovaPessoa::comDocumento($nome, $cnpj, TipoPerfil::CLIENTE))`, `saldoAtual()`,
`contaConectada()` (o `idEmpresa` identifica a empresa e é o que `revogar()` pede).

## Limites

600 chamadas por minuto e 10 por segundo, **por empresa conectada**. O 429 sobe como
`RateLimitException` com `getRetryAfter()`; o SDK não espera sozinho, para não segurar uma tela.
Em rotina, deixe o restante para a próxima execução.

## Testes na sua aplicação

`Testing\FakeContaAzul` implementa `ContaAzulInterface` em memória e valida como a API (conta,
categoria, centro e pessoa precisam existir):

```php
$fake = new FakeContaAzul();
$caixa = $fake->adicionarConta('Caixa');
$frete = $fake->adicionarCategoria('Frete');
// ... roda o seu fluxo ...
self::assertCount(1, $fake->lancamentos);

// A resposta se perdeu depois de criar: o seu fluxo não pode criar de novo.
$fake->falharNaProxima('criarLancamento', new TransportException('timeout'), executarAntes: true);
```

## Sem sandbox

O Conta Azul não tem ambiente de homologação: o app de desenvolvimento dá uma conta de teste (30
dias, extensível). `examples/testar_conta_dev.php` faz o OAuth e um ciclo completo (criar, ler,
baixar, desfazer, perda) nessa conta. Nunca rode o passo `lancamento` numa empresa real.

O que foi testado nela, e onde a API se comporta diferente da documentação oficial, está em
[`docs/api-conta-azul.md`](docs/api-conta-azul.md).

## Desenvolvimento

```
composer install
vendor/bin/phpunit
```

Ao mudar o SDK: teste com HTTP simulado (`tests/FakeHttpClientAdapter.php`) e, se a mudança depende de
comportamento da API, confirme na conta de desenvolvimento e registre em `docs/api-conta-azul.md`
(marcando o que foi testado). Atualize o `CHANGELOG.md`. Tag e push só com combinação prévia: outros
projetos puxam o pacote por tag.
