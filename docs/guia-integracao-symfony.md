# Guia: integrar o Conta Azul num projeto Symfony

Passo a passo para ligar um projeto do ecossistema (MEMOD, smartWine, Organizzeme ou um novo) ao Conta
Azul com este SDK. Cada passo diz **o que fazer**, **por quê** e **a armadilha** que já custou tempo.

Pré-requisito: Symfony 7, Doctrine ORM 3, MySQL/MariaDB ou PostgreSQL (o passo 3 usa
`SELECT ... FOR UPDATE`, que o SQLite não tem).

Sumário:

1. [App no Portal do Desenvolvedor](#1-app-no-portal-do-desenvolvedor)
2. [Instalar e configurar o serviço](#2-instalar-e-configurar-o-serviço)
3. [Tabela da conexão e token store](#3-tabela-da-conexão-e-token-store)
4. [Conectar: rota de autorização e callback](#4-conectar-rota-de-autorização-e-callback)
5. [Um client por conexão](#5-um-client-por-conexão)
6. [De-para (categorias, contas, centros de custo, pessoas)](#6-de-para)
7. [Enviar sem duplicar: o registro de envio](#7-enviar-sem-duplicar-o-registro-de-envio)
8. [Rotina, limite de chamadas e conexão caída](#8-rotina-limite-de-chamadas-e-conexão-caída)
9. [Testes](#9-testes)
10. [Checklist de entrega](#10-checklist-de-entrega)

---

## 1. App no Portal do Desenvolvedor

Em <https://developers.contaazul.com>, **Minhas Aplicações**:

| Tipo | Para quê | URL de redirecionamento |
|---|---|---|
| Desenvolvimento | testar com uma empresa de teste (30 dias, extensível, dados fictícios) | `https://contaazul.com` (fixa) |
| Produção | empresas reais dos seus clientes | a rota de callback do seu sistema (passo 4) |

- Um app serve a **todas** as empresas que se conectarem. Cada empresa autoriza uma vez.
- O `client_secret` é do sistema, não do cliente: vai no `.env.local` do servidor, nunca no banco
  nem no git. O Conta Azul avisa que, em caso de vazamento, apaga o app sem aviso.
- **Armadilha (app de desenvolvimento):** a URL de redirecionamento é o site do Conta Azul, então o
  callback nunca chega no seu sistema. Para testar, use `examples/testar_conta_dev.php` (gera a URL;
  depois de autorizar, copie o `code` da barra de endereço e troque em até 3 minutos).
- **Armadilha:** a empresa de teste vem sem nenhuma conta financeira, e a API não cria contas.
  Crie pelo menos uma pela tela do Conta Azul antes de testar lançamentos.

## 2. Instalar e configurar o serviço

`composer.json`:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/betocampoy/champs-sdk-conta-azul.git" }
  ],
  "require": { "betocampoy/champs-sdk-conta-azul": "^0.1" }
}
```

`.env` (versionado, vazio) e `.env.local` (servidor, com os valores):

```dotenv
CONTA_AZUL_CLIENT_ID=
CONTA_AZUL_CLIENT_SECRET=
CONTA_AZUL_REDIRECT_URI=
```

`config/services.yaml`:

```yaml
services:
    BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth:
        arguments:
            $clientId: '%env(CONTA_AZUL_CLIENT_ID)%'
            $clientSecret: '%env(CONTA_AZUL_CLIENT_SECRET)%'
            $redirectUri: '%env(CONTA_AZUL_REDIRECT_URI)%'
```

Variável vazia não quebra o container: `ContaAzulOAuth` só cobra as credenciais no uso. Use
`$oauth->isConfigurado()` para esconder o botão "Conectar" numa instalação sem app.

## 3. Tabela da conexão e token store

Uma **conexão** é uma empresa do Conta Azul autorizada no seu sistema. Quem é o dono dela é decisão de
cada projeto (no MEMOD, o Tenant, que libera para as Unidades; num projeto sem multi-empresa, uma
linha só).

Entidade mínima:

```php
#[ORM\Entity]
#[ORM\Table(name: 'app_conta_azul_conexao')]
#[ORM\UniqueConstraint(columns: ['dono_id', 'id_empresa'])]
class ContaAzulConexao
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    // dono (tenant, empresa, usuário...) — do seu domínio

    #[ORM\Column(length: 120)]
    private string $apelido;

    /** `id_empresa` do Conta Azul: a mesma empresa conectada duas vezes é erro (passo 4). */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $idEmpresa = null;

    /** Tokens cifrados (JSON de Tokens::toArray()). Escrito SÓ pelo token store. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $tokens = null;

    /** conectada | reautorizar | desconectada */
    #[ORM\Column(length: 20)]
    private string $situacao = 'desconectada';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $ultimoErro = null;
}
```

### O token store — leia antes de implementar

O Conta Azul **rotaciona o refresh token**: cada renovação devolve um novo e mata o anterior. Se a
rotina e uma tela renovarem ao mesmo tempo, as duas mandam o mesmo refresh token, uma recebe
`invalid_refresh_token` e o token que sobra gravado pode ser o morto: a conexão cai e o cliente precisa
autorizar de novo. Por isso o contrato tem `atualizar()`, que roda a renovação **com trava**.

Implementação com DBAL (recomendada):

```php
use BetoCampoy\Champs\ContaAzulSdk\Auth\Tokens;
use BetoCampoy\Champs\ContaAzulSdk\Contracts\TokenStoreInterface;
use Doctrine\DBAL\Connection;

/**
 * Tokens do Conta Azul na tabela da conexão, cifrados. A renovação roda dentro de
 * SELECT ... FOR UPDATE: duas renovações simultâneas derrubariam a conexão (o refresh token
 * rotaciona). Ver docs/guia-integracao-symfony.md do champs-sdk-conta-azul.
 */
final class DoctrineContaAzulTokenStore implements TokenStoreInterface
{
    private const TABELA = 'app_conta_azul_conexao';

    public function __construct(
        private readonly Connection $db,
        private readonly MeuCifrador $cifrador,
    ) {}

    public function get(string $conexao): ?Tokens
    {
        $cifrado = $this->db->fetchOne('SELECT tokens FROM ' . self::TABELA . ' WHERE id = ?', [$conexao]);

        return $this->abrir($cifrado);
    }

    public function atualizar(string $conexao, \Closure $operacao): Tokens
    {
        return $this->db->transactional(function (Connection $db) use ($conexao, $operacao): Tokens {
            $cifrado = $db->fetchOne('SELECT tokens FROM ' . self::TABELA . ' WHERE id = ? FOR UPDATE', [$conexao]);
            if ($cifrado === false) {
                throw new \RuntimeException(sprintf('Conexão Conta Azul %s não existe.', $conexao));
            }
            $atual = $this->abrir($cifrado);
            $novo = $operacao($atual);   // pode chamar o Conta Azul para renovar
            if ($novo !== $atual) {
                $db->update(self::TABELA, [
                    'tokens' => $this->cifrador->cifrar(json_encode($novo->toArray(), JSON_THROW_ON_ERROR)),
                    'situacao' => 'conectada',
                    'ultimo_erro' => null,
                ], ['id' => $conexao]);
            }

            return $novo;
        });
    }

    public function remover(string $conexao): void
    {
        $this->db->update(self::TABELA, ['tokens' => null, 'situacao' => 'desconectada'], ['id' => $conexao]);
    }

    private function abrir(mixed $cifrado): ?Tokens
    {
        if (!is_string($cifrado) || $cifrado === '') {
            return null;
        }

        return Tokens::fromArray(json_decode($this->cifrador->decifrar($cifrado), true, 512, JSON_THROW_ON_ERROR));
    }
}
```

Armadilhas:

- **DBAL, não `EntityManager::find(..., LockMode::PESSIMISTIC_WRITE)`**: se a entidade já estiver no
  identity map, o Doctrine trava a linha mas **não relê** os dados, e você renova com o token velho.
  (Se insistir no ORM, use `$em->refresh($conexao, LockMode::PESSIMISTIC_WRITE)` dentro da transação.)
- **Nunca em cache** (PSR-6, Redis com TTL): o refresh token vale até 2 anos e não pode sumir num
  `cache:clear`.
- **Cifrado**: use o cifrador do projeto (no MEMOD, `App\Service\Crypto\SegredoCipher`). Sem um, o
  mínimo é `sodium_crypto_secretbox` com a chave no `.env.local`.
- Se o `UPDATE` falhar depois de o Conta Azul ter renovado, o refresh novo se perde e a conexão cai.
  É raro e o efeito é só pedir nova autorização; não tente "consertar" guardando token fora da
  transação.

## 4. Conectar: rota de autorização e callback

```php
use BetoCampoy\Champs\ContaAzulSdk\Auth\ContaAzulOAuth;
use BetoCampoy\Champs\ContaAzulSdk\ContaAzulClient;

#[Route('/configuracao/conta-azul/{id}/conectar', methods: ['POST'])]
public function conectar(ContaAzulConexao $conexao, Request $request, ContaAzulOAuth $oauth): Response
{
    // CSRF do botão + permissão de quem gerencia a integração
    $state = ContaAzulOAuth::novoState();
    $request->getSession()->set('conta_azul_oauth', ['state' => $state, 'conexao' => $conexao->getId()]);

    return $this->redirect($oauth->urlAutorizacao($state));
}

/** A URL desta rota é a URL de redirecionamento cadastrada no app de produção, letra por letra. */
#[Route('/configuracao/conta-azul/callback', methods: ['GET'])]
public function callback(Request $request, ContaAzulOAuth $oauth, DoctrineContaAzulTokenStore $store): Response
{
    $pendente = $request->getSession()->remove('conta_azul_oauth');
    if (!is_array($pendente) || !hash_equals($pendente['state'], (string) $request->query->get('state'))) {
        throw $this->createAccessDeniedException();   // state errado: CSRF ou aba velha
    }
    if ($request->query->has('error')) {
        // o usuário negou a autorização: volte para a tela com aviso
    }

    $conexao = $this->repo->find($pendente['conexao']);   // e confira que é do usuário/tenant atual
    $tokens = $oauth->trocarCodigo((string) $request->query->get('code'));   // vale 3 minutos
    $store->atualizar((string) $conexao->getId(), static fn () => $tokens);

    $empresa = ContaAzulClient::create($oauth, $store, (string) $conexao->getId())->contaConectada();
    // Grave $empresa->idEmpresa e $empresa->nome() na conexão. Se outra conexão do mesmo dono já
    // tem esse idEmpresa, avise: é a mesma empresa duas vezes (duas autorizações, dois refresh tokens).
}
```

Armadilhas:

- `redirect_uri` precisa ser **idêntica** à cadastrada (com ou sem `www`, barra no fim, `https`).
- O `code` vale **3 minutos** e uma vez só.
- Desconectar: `$oauth->revogar($accessToken, $conexao->getIdEmpresa())` e depois `$store->remover(...)`.
  `revogar()` é idempotente.

## 5. Um client por conexão

```php
/** Monta o client do Conta Azul de uma conexão. Única porta de entrada para a API. */
final class ContaAzulFactory
{
    public function __construct(
        private readonly ContaAzulOAuth $oauth,
        private readonly DoctrineContaAzulTokenStore $store,
    ) {}

    public function para(ContaAzulConexao $conexao): ContaAzulInterface
    {
        return ContaAzulClient::create($this->oauth, $this->store, (string) $conexao->getId());
    }
}
```

O código do projeto depende de `ContaAzulInterface`, não de `ContaAzulClient`: nos testes, a factory
devolve um `FakeContaAzul` (passo 9).

## 6. De-para

Os lançamentos exigem **UUID** de conta financeira, categoria e cliente/fornecedor (centro de custo é
opcional). Nome não serve: o projeto precisa de uma tabela de correspondência por conexão.

```
app_conta_azul_depara
  conexao_id, tipo (categoria | centro_custo | conta | pessoa), chave_local, id_remoto, nome_remoto
  UNIQUE (conexao_id, tipo, chave_local)
```

Tela: para cada item local, um `<select>` com a lista do Conta Azul (`categorias()`,
`centrosDeCusto()`, `contasFinanceiras()`), pré-selecionado com `SugestaoDePara::sugerir()`. O usuário
confirma; nunca envie com a sugestão sem confirmação.

```php
$opcoes = [];
foreach (Paginacao::todos(fn (int $p) => $conta->categorias('RECEITA', pagina: $p)) as $c) {
    $opcoes[$c->id] = $c->nome;
}
$sugerida = SugestaoDePara::sugerir($categoriaLocal->getNome(), $opcoes);
```

- Conta financeira: a lista vazia quer dizer que a empresa não cadastrou contas. Diga isso na tela
  ("crie as contas no Conta Azul e volte aqui"): a API não cria.
- Centro de custo pode ser criado pela API (`criarCentroDeCusto()`); categoria e conta, não.
- Pessoa: procure por documento (`pessoasPorDocumento()`) e crie se faltar
  (`criarPessoa(NovaPessoa::comDocumento(...))`). Grave o id no de-para para não procurar de novo.
- Guarde o `nome_remoto` para a tela mostrar o que está ligado sem chamar a API.
- Sem de-para para algum item, o lançamento fica **bloqueado** com o motivo. Não use um padrão
  "parecido".

## 7. Enviar sem duplicar: o registro de envio

A API **não tem idempotência**: a mesma `referencia_externa` enviada duas vezes cria dois lançamentos
(testado). A única proteção é uma linha por lançamento no seu banco, com chave única.

```
app_conta_azul_lancamento
  conexao_id, origem, origem_id                          UNIQUE (origem, origem_id)
  referencia                                              ex. "caixa-123" (vai em referencia_externa)
  situacao     pendente | enviando | lancado | baixado | bloqueado | erro | verificar
  evento_id, parcela_id, baixa_id
  tentativas, ultimo_erro, atualizado_em
```

O fluxo de um lançamento (a rotina chama para cada linha pendente):

```php
use BetoCampoy\Champs\ContaAzulSdk\Dto\FiltroParcelas;
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\{ApiException, AuthenticationException, RateLimitException, ReautorizacaoNecessariaException, TransportException};

public function processar(Envio $envio, ContaAzulInterface $conta): void
{
    if ($envio->situacao === 'verificar') {
        $this->verificar($envio, $conta);
        return;
    }

    if ($envio->eventoId === null) {
        $lancamento = $this->montar($envio);          // pode marcar 'bloqueado' (falta de-para)
        $envio->situacao = 'enviando';
        $this->em->flush();                            // ANTES do POST

        try {
            $criado = $conta->criarLancamento($lancamento);
        } catch (RateLimitException | AuthenticationException | ReautorizacaoNecessariaException $e) {
            // 429, 401 persistente ou conexão caída: recusado antes de processar, nada foi criado.
            $envio->situacao = 'pendente';
            $this->em->flush();
            throw $e;                                  // a rotina para ESTA conexão (passo 8)
        } catch (TransportException $e) {              // rede: PODE ter sido criado
            $envio->situacao = 'verificar';
            $envio->ultimoErro = $e->getMessage();
            $this->em->flush();
            return;
        } catch (ApiException $e) {
            if ($e->isErroDoServidor()) {              // 5xx: PODE ter sido criado
                $envio->situacao = 'verificar';
            } else {                                   // 400 e outros 4xx: nada foi criado, repetir não adianta
                $envio->situacao = 'erro';
            }
            $envio->ultimoErro = $e->getMessage();
            $this->em->flush();
            return;
        }
        $envio->eventoId = $criado->id;
        $envio->parcelaId = $criado->parcela()->id;
        $envio->situacao = 'lancado';
        $this->em->flush();                            // logo depois do POST
    }

    if ($this->estaPago($envio) && $envio->baixaId === null) {
        $baixa = $conta->baixar($envio->parcelaId, $this->montarBaixa($envio));
        $envio->baixaId = $baixa->id;
        $envio->situacao = 'baixado';
        $this->em->flush();
    }
}

/** A resposta do POST se perdeu: procura antes de criar de novo. */
private function verificar(Envio $envio, ContaAzulInterface $conta): void
{
    $vencimento = $envio->vencimento();
    $achados = $conta->buscarParcelas($envio->tipo(), new FiltroParcelas($vencimento, $vencimento, descricao: $envio->descricao()));
    foreach ($achados->itens as $item) {
        $parcela = $conta->parcela($item->id);
        if ($parcela->codigoReferencia === $envio->referencia) {
            $envio->eventoId = $parcela->eventoId;
            $envio->parcelaId = $parcela->id;
            $envio->situacao = $parcela->isQuitada() ? 'baixado' : 'lancado';
            $this->em->flush();
            return;
        }
    }
    $envio->situacao = 'pendente';   // não existe lá: seguro criar
    $this->em->flush();
}
```

Regras que valem para qualquer origem:

- **`enviando` antes do POST, ids logo depois.** Um processo que morre no meio deixa `enviando`; a
  rotina trata `enviando` antigo (mais de alguns minutos) como `verificar`.
- **Nunca repita o POST às cegas** depois de rede/5xx. O SDK também não repete.
- **Criado e não baixado é estado normal** (falha entre as duas chamadas): a próxima rodada só baixa.
- `referencia_externa` aparece para o usuário do Conta Azul: use algo legível e sem nome interno do
  sistema (no MEMOD, `caixa-123`, `fatura-45`).
- Cancelado do seu lado depois de enviado: `excluirBaixa()` (se houver) e
  `alterarParcela($id, AlteracaoParcela::perda($parcela->versao, $data, $valor))`. A perda vai
  **sozinha** no pedido.
- Mudou algo depois de enviado (vencimento, forma): `alterarParcela()` com a `versao` atual
  (`AlteracaoParcela::novoVencimento($conta->parcela($id), $data)`).
- Dinheiro como string com ponto (`'99.90'`). O SDK soma em centavos e recusa o que a API recusaria
  (rateio ≠ total, categoria repetida). Para várias linhas na mesma categoria, `Rateio::agrupar()`
  (já embutido em `NovoLancamento::aVista()`).
- Baixa: `valorBruto` é o valor da parcela; juros e multa vão à parte (testado).

## 8. Rotina, limite de chamadas e conexão caída

- **Polling, não webhook**: o Conta Azul não tem webhook. Uma rotina a cada poucos minutos processa
  os pendentes (no ecossistema, pelo `champs-cron-monitor`, ver `rotinas-cron.md` cross-project).
- **Limite: 600 por minuto e 10 por segundo, por empresa conectada.** Um lançamento pago custa 2
  chamadas (+1 por renovação de token, a cada hora). No 429, `RateLimitException::getRetryAfter()`;
  em rotina, pare aquela conexão e deixe o resto para a próxima execução. Não durma em tela.
- **`ReautorizacaoNecessariaException`** (de qualquer chamada): marque a conexão como `reautorizar`,
  pare de processar os envios dela e avise quem administra (o botão "Conectar" volta a valer). Os
  envios ficam pendentes e saem sozinhos depois da nova autorização.
- **`CredenciaisInvalidasException`**: o `client_id`/`client_secret` do sistema está errado. Vale para
  todas as conexões: alerta para quem mantém o servidor, não para o cliente.
- **Mudanças do lado deles**: `alteracoes($de, $ate)` devolve os ids alterados no período (sem dizer o
  quê). Útil para conferir se alguém mexeu num lançamento que o sistema enviou.

## 9. Testes

`Testing\FakeContaAzul` implementa `ContaAzulInterface` em memória e recusa o que a API recusaria
(conta, categoria, centro e pessoa inexistentes):

```php
use BetoCampoy\Champs\ContaAzulSdk\Exceptions\TransportException;
use BetoCampoy\Champs\ContaAzulSdk\Testing\FakeContaAzul;

$fake = new FakeContaAzul();
$caixa = $fake->adicionarConta('Caixa', 'CAIXINHA');
$frete = $fake->adicionarCategoria('Fretes recebidos', 'RECEITA');
$balcao = $fake->adicionarPessoa('CLIENTE BALCÃO');
// grave o de-para apontando para esses ids e troque a factory para devolver $fake

$this->sincronizador->processar($envio, $fake);

self::assertCount(1, $fake->lancamentos);
self::assertTrue($fake->parcela($envio->parcelaId)->isQuitada());
```

Os testes que todo projeto deve ter (são os erros caros):

| Cenário | Como simular | O que conferir |
|---|---|---|
| Resposta perdida depois de criar | `$fake->falharNaProxima('criarLancamento', new TransportException('x'), executarAntes: true)` | situação `verificar`; a próxima rodada **acha** o lançamento e não cria outro (`count($fake->lancamentos) === 1`) |
| Falha antes de criar | `falharNaProxima('criarLancamento', new TransportException('x'))` | `verificar` → não acha → cria uma vez só |
| Falha entre criar e baixar | `falharNaProxima('baixar', ...)` | fica `lancado`; a próxima rodada só baixa |
| Erro de dados (400) | categoria fora do fake | `erro` com a mensagem, sem nova tentativa |
| Conexão caída | `falharNaProxima('criarLancamento', new ReautorizacaoNecessariaException('x'))` | conexão `reautorizar`, envio continua pendente |
| Cancelado depois de enviado | processar o cancelamento | parcela `PERDIDO` no fake |

O token store do projeto também merece um teste: duas chamadas a `atualizar()` não podem renovar duas
vezes (a segunda relê e usa o token novo).

## 10. Checklist de entrega

- [ ] `.env` com as 3 variáveis vazias; `.env.local` do servidor preenchido; nada no git.
- [ ] URL de callback de produção cadastrada no app, idêntica à rota.
- [ ] Token store com `FOR UPDATE` e cifrado; nunca cache.
- [ ] Mesma empresa conectada duas vezes é barrada (`idEmpresa`).
- [ ] De-para completo antes do primeiro envio; item sem de-para fica bloqueado com motivo.
- [ ] Registro de envio com UNIQUE (origem, origem_id); `enviando` antes do POST.
- [ ] `verificar` implementado e testado com `executarAntes: true`.
- [ ] Rotina registrada no painel de rotinas, com o tratamento de 429 e de conexão caída.
- [ ] Tela de pendências: bloqueados, erros e `reautorizar`, com "tentar de novo".
- [ ] Doc funcional da feature explicando o que vai para o Conta Azul e quando.

Referências: [`referencia.md`](referencia.md) (classes e métodos) e
[`api-conta-azul.md`](api-conta-azul.md) (comportamento da API, oficial e observado).
