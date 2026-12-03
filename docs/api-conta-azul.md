# A API do Conta Azul: o que a documentação diz e o que vimos

Para quem vai mexer no SDK ou depurar uma integração. Documentação oficial:
<https://developers.contaazul.com/introduction> (índice em `/llms.txt`, histórico em `/changelog.md`).
"Testado" = rodado contra a conta de desenvolvimento em 2026-12-03.

## Autenticação

| Item | Valor |
|---|---|
| Autorização | `https://login.contaazul.com/#/oauth/authorize?response_type=code&client_id=…&redirect_uri=…&state=…&scope=openid+profile+aws.cognito.signin.user.admin` |
| Token | `POST https://api-v2.contaazul.com/oauth/token`, `Authorization: Basic base64(client_id:client_secret)`, formulário: `grant_type=authorization_code&code&redirect_uri` ou `grant_type=refresh_token&refresh_token` |
| Resposta | `access_token`, `refresh_token`, `expires_in` (3600), `token_type`. Não vem validade do refresh token |
| Validades | `code`: 3 min, uso único. Access token: 1 h. Refresh token: até 2 anos **ou até a próxima renovação** |
| Rotação | Cada renovação devolve refresh token novo e invalida o anterior |
| Erros do token | 400 `{"error": "invalid_grant", "error_subtype": "access_revoked" \| "invalid_refresh_token" \| "invalid_client", "error_description"}` |
| Revogar | `DELETE https://api-v2.contaazul.com/oauth/connections/{id_empresa}` com Bearer; 204 (também se já revogado); 404 se não há conexão. O access token segue válido até expirar |
| Uma autorização por empresa | Sim; cada uma tem os próprios tokens |

## Chamadas

- Base `https://api-v2.contaazul.com`, `Authorization: Bearer <access_token>`, JSON.
- Limite: **600 por minuto e 10 por segundo, por empresa conectada**. 429 com
  `{"error": "too_many_requests", "error_description"}` e header `Retry-After` (desde 2026-11-04).
- Erros em `/v1/financeiro`, `/v1/categorias`, `/v1/centro-de-custo`, `/v1/conta-financeira`:
  `{"error": "<mensagem>"}` (desde 19/10/2026; antes `{"code","message"}`).
- Sem webhook: só polling (`/v1/financeiro/eventos-financeiros/alteracoes`).
- Sem sandbox: o app de desenvolvimento dá uma empresa de teste.

## Lançamentos

- Caminho recomendado: `POST /v1/financeiro/contas-a-receber` e `/contas-a-pagar`. As rotas antigas
  (`/eventos-financeiros/contas-a-…`) continuam existindo, mas não aceitam `referencia_externa`.
- **Síncrono**: 201 com `id`, `versao` e `condicao_pagamento.parcelas[].id`. O retorno antigo por
  protocolo (202 + `GET /v1/protocolo/{id}`) acabou em 18 ou 19/10/2026 (a doc tem as duas datas).
  **Testado.**
- `valor` = soma do `rateio` (senão 400 "Rateio diferente do valor do evento"). Categoria não pode
  repetir no rateio. `rateio_centro_custo` opcional, soma ≤ valor da categoria. **Testado** com centro.
- Parcela exige `conta_financeira`; nasce em aberto. Não há como criar já paga.
- `referencia_externa` volta na parcela como `evento.codigo_referencia` (**testado**, a doc não diz).
- **A mesma `referencia_externa` duas vezes cria dois lançamentos** (**testado**). Não há
  idempotência nem filtro por referência.
- Não existe `DELETE` nem `PATCH` de lançamento, só de parcela e de baixa.

## Parcela e baixa

- `GET /v1/financeiro/eventos-financeiros/parcelas/{id}`: `status` `PENDENTE` (= em aberto),
  `QUITADO`, `RECEBIDO_PARCIAL`, `ATRASADO`, `CANCELADO`, `RENEGOCIADO`, `PERDIDO`; `versao`; composição
  em `valor_composicao`; `baixas[]`; `evento{id, tipo, codigo_referencia, rateio}`.
- `PATCH .../parcelas/{id}`: exige `versao` atual. Alteração comum exige `composicao_valor.valor_bruto`.
  **Perda vai sozinha**: `{"versao", "perda": {"data", "valor"}}`; com qualquer outro campo, 400 "Não é
  possível alterar a perda e outros campos da parcela na mesma requisição" (**testado**, a doc não diz).
  Resultado: `PERDIDO`.
- `POST .../parcelas/{id}/baixa`: `data_pagamento`, `composicao_valor{valor_bruto, juros, multa,
  desconto, taxa}`, `conta_financeira`, `metodo_pagamento`, `nsu`, `observacao`. Responde **200** (não
  201). `valor_bruto` é o valor da parcela; juros e multa à parte: parcela de 2,00 baixada com
  2,00 + 0,30 + 0,04 ficou `QUITADO`, `valor_pago` 2,00, total na busca 2,34 (**testado**).
- `DELETE .../parcelas/baixa/{id}`: parcela volta a `PENDENTE` (**testado**).

## Busca e catálogos

- `GET .../contas-a-receber/buscar` (e `contas-a-pagar/buscar`): `data_vencimento_de/ate` obrigatórios;
  `status`, `ids_*` como parâmetro repetido (`status=A&status=B`, **testado**); resposta com
  `status_traduzido` (`EM_ABERTO`, `RECEBIDO`, `ATRASADO`...) e `total` com juros/multa.
- `GET /v1/conta-financeira`: `itens`/`itens_totais`. **Não há POST**: conta financeira só pela tela.
  A empresa de teste vem sem nenhuma.
- `GET /v1/categorias`: `permite_apenas_filhos` obrigatório. A empresa de teste vem com o plano de
  contas padrão (mais de 100 categorias). Não há POST.
- `GET/POST /v1/centro-de-custo`: a listagem veio com `itens` (a doc diz `items`). POST responde 200
  (**testado**).
- `GET /v1/pessoas`: `items`/`totalItems`; filtros `busca`, `documentos`. **`tamanho_pagina` só 10, 20,
  50, 100, 200, 500 ou 1000** (400 com outro valor, **testado**, a doc não diz).
- `GET /v1/pessoas/conta-conectada`: `id_empresa` (numérico na conta de teste: `3592688`),
  `razao_social`, `nome_fantasia`, `documento` (veio vazio), `email`.

## O que a API não tem

- Conciliação bancária, importação de extrato/OFX (o `conciliado` da parcela é só leitura).
- Transferência entre contas (só `GET /v1/financeiro/transferencias`).
- Criar conta financeira ou categoria.
- Registrar boleto emitido por outro banco (a cobrança da API emite boleto do próprio Conta Azul).
- Webhook e sandbox.

## Em aberto

- Plano do Conta Azul exigido para usar a API e se o app de produção passa por aprovação.
- Se autorizar a mesma empresa duas vezes derruba a autorização anterior.
