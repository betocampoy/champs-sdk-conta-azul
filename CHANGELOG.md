# Changelog

## [0.2.0]

### Adicionado
- `Envio\Orquestrador`: lançar, conferir, baixar, alterar e cancelar sem duplicar, sobre um registro
  da aplicação (`Envio\RegistroEnvioInterface` + `Envio\GravadorEnvioInterface`). ENVIANDO gravado
  antes do POST; rede/5xx → VERIFICAR (confere pela busca + `codigo_referencia`, com carência antes de
  concluir que não foi criado); 4xx → ERRO; 404 de parcela → ACAO_MANUAL; 429 e conexão caída sobem
  com o registro de volta à situação anterior. Baixa, alteração e cancelamento leem a parcela antes.
- `Envio\SituacaoEnvio` e `Envio\CriterioBusca`.
- `Testing\RegistroEnvioEmMemoria`.

## [0.1.0]

### Adicionado
- `ContaAzulOAuth`: URL de autorização, troca do código, renovação e revogação
  (`DELETE /oauth/connections/{id_empresa}`). Erros do `/oauth/token` viram
  `ReautorizacaoNecessariaException` (`access_revoked`, `invalid_refresh_token`) ou
  `CredenciaisInvalidasException` (`invalid_client`).
- `TokenStoreInterface` com `atualizar()` sob trava: o Conta Azul rotaciona o refresh token a cada
  renovação, e duas renovações simultâneas derrubariam a conexão. `TokenManager` relê o token
  dentro da trava e só renova se ainda precisar. `InMemoryTokenStore` para testes.
- `ContaAzulClient`: empresa conectada, contas financeiras e saldo, categorias, centros de custo,
  pessoas, contas a receber e a pagar (`/v1/financeiro/contas-a-receber|contas-a-pagar`, síncrono),
  parcela (ler e alterar), baixa (criar e excluir), busca de parcelas e alterações. Um 401 renova
  o token uma vez; 429 sobe com `Retry-After`; POST nunca é repetido.
- `NovoLancamento`, `Rateio` (com `agrupar()`), `NovaParcela`, `NovaBaixa`, `AlteracaoParcela`:
  dinheiro em centavos, validação das regras da API antes da chamada.
- `FakeContaAzul`, para os testes da aplicação, com falha simulada depois de executar.
- `SugestaoDePara` e `Paginacao`.
- `examples/testar_conta_dev.php`: OAuth e as dúvidas da fase 0 na conta de desenvolvimento.
- Testado contra a conta de desenvolvimento (2026-12-03): `AlteracaoParcela::perda()` manda a perda
  sozinha (a API recusa perda com outros campos); `pessoas()` valida o tamanho de página aceito
  (10, 20, 50, 100, 200, 500, 1000).
- `ContaAzulOAuth` não lança mais na construção com credencial vazia (o container de um projeto sem o
  app configurado não quebra); `isConfigurado()` e a cobrança no uso (`CredenciaisInvalidasException`).
- Documentação: `docs/guia-integracao-symfony.md` (passo a passo num projeto), `docs/referencia.md`
  (classes e exceções) e `docs/api-conta-azul.md` (comportamento da API, oficial e testado).
