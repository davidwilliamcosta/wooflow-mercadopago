# Orders API do Mercado Pago: notas da Fase 0

Evidências de chamadas reais (30/nov/2026, credencial de teste, API `https://api.mercadopago.com`). Nenhuma credencial aparece aqui. Ids de pedido de teste são descartáveis.

## Resolvido

| # | Incógnita | Resultado |
|---|---|---|
| 1 | Credencial de teste vale na Orders? | **Sim.** `POST /v1/orders` com o access token do usuário de teste (par de teste) cria pedidos com `processing_mode:"automatic"`. Não precisa de credencial de produção para testar. |
| 5 | Meios de pagamento, parcelas, documentos | Endpoints respondem com o token de teste (ver `scripts` no plano). Tipos de documento do Brasil: CPF e CNPJ. |
| 7 | Id do boleto | `boleto` é aceito (`type:"ticket"`). `bolbradesco` também; usar `boleto`. |

## Formas de resposta

- Sucesso: HTTP 201, corpo é o pedido.
- **Recusa vem como HTTP 402** com `errors[]` (`code:"failed"`, `details:["PAY…: rejected_by_issuer"]`) e `data` com o pedido completo (`transactions.payments[].status_detail`). O cliente deve ler `data`, não tratar como erro de transporte.
- Status do pedido/pagamento observados:
  - `action_required` + `waiting_transfer` (Pix) / `waiting_payment` (boleto);
  - `processed` + `accredited` (aprovado); `partially_refunded`;
  - `processing` + `in_process` (cartão com titular `CONT`; **continua `in_process` após minutos**, só resolve por webhook/consulta);
  - `failed` + `rejected_by_issuer` | `insufficient_amount` | `bad_filled_card_data`;
  - `refunded`.
- Cartão: o BIN precisa ser reconhecido. Mastercard `5031 4332 1540 6351` dá 422 `unprocessable_content`; usar Visa `4235 6477 2802 5682` ou Mastercard `5480 8328 0103 3311` (id `master`). Titulares do sandbox: `APRO` aprova, `OTHE`/`FUND`/`SECU` recusam, `CONT` pendente.
- Tempos em ISO-8601 (`PT30M`, `P3D`). Idempotência por `X-Idempotency-Key`.

## Reembolso

- `POST /v1/orders/{id}/refund` com `{}` (total) ou `transactions` (parcial). Cartão: funciona, pedido vai a `refunded`.
- **Pix no sandbox: HTTP 500 `internal_error`** e o reembolso fica registrado com `status:"failed"` no pedido. Provável limitação do sandbox; repetir em produção com valor mínimo antes da 1.0. O plugin deve tratar o 500 como "tente de novo" e **não** marcar o pedido como reembolsado.
- Corpo parcial: `{"transactions":[{"id":"PAY…","amount":"5.00"}]}` (id do pagamento, valor em string). Os reembolsos voltam em `transactions.refunds[]`; o pedido fica `processed/partially_refunded` até somar o total, quando vira `refunded`. Repetir depois de reembolsado por inteiro: 409 `order_already_refunded`.
- Chave de idempotência do reembolso inclui o valor já reembolsado e o valor pedido (`refund_<já>_<valor>`); a tentativa só sobe em falha.

## Cancelamento e expiração (Fase 2, medido em 01/dez/2026)

- `POST /v1/orders/{id}/cancel` com corpo `{}` cancela pedido Pix pendente (`canceled`). O cliente HTTP precisa enviar `{}` e não corpo vazio.
- `expiration_time` do pagamento é duração ISO-8601 (`PT1H30M`, `P1D`), de 30 min a 30 dias. O plugin agenda o cron 60 s depois do vencimento; ele reconsulta antes de cancelar e reagenda 10 min depois se a API falhar.
- Recusa 402 traz o pedido inteiro em `data` (útil para registrar o motivo).
- Reconsulta de pedido inexistente: 404. No webhook isso responde 200 (evita reentrega infinita); qualquer outra falha responde 500 para o Mercado Pago tentar de novo.
- Entrega do webhook de pedido sai logo após criar o pedido Pix, sem pagamento; o plugin só age depois da reconsulta.
- Validado ao vivo no site de teste: criação do Pix, QR na página de obrigado, polling (403 com chave errada), webhooks reais aceitos, assinatura inválida/ausente recusada (401), cancelamento por expiração, reembolso de pedido não pago recusado. Simulados sobre o objeto da API (sem pagar): pago, pago a menor (fica `on-hold`), reembolso parcial e total (sem duplicar no Woo), chargeback (uma nota), `failed`, `waiting_retry` (ignorado), `external_reference` ou id divergentes (ignorados). **Não validado:** pagamento real do Pix e reembolso real (o sandbox não paga Pix e responde 500 ao reembolsar).

## 3DS (documentação oficial, lida em 30/nov)

Página: `/developers/pt/docs/checkout-api-orders/payment-management/integrate-3ds`.

- Opcional. Padrão (sem o nó) é `never`. Nó: `config.online.transaction_security` com `validation` (`on_fraud_risk` | `never`) e `liability_shift` (`required`; não enviar com `never`).
- Com desafio: pedido e pagamento em `action_required` / `pending_challenge`; URL em `transactions.payments[i].payment_method.transaction_security.url`. Exibir em **iframe** na página do checkout. O comprador tem **40 minutos**.
- O iframe avisa por `window.postMessage` com `status:"COMPLETE"`, **que não garante pagamento aprovado**: consultar `GET /v1/orders/{id}`.
- Finais: `processed/accredited` (aprovado), `failed/cc_rejected_3ds_challenge` (desafio falhou), `canceled/expired` (passou 40 min, criar pedido novo). `payment_method.transaction_security.status`: `authenticated`, `attempted`, `not_authenticated`.
- Sandbox: o titular escolhe o cenário (`APRO-AUTH`, `APRO-ATMT`, `OTHE-NAUT`, `APRO-CHOK` e `OTHE-CHNO` com desafio).
- **Medido aqui:** criando o pedido só pelo servidor, com token de cartão gerado por `/v1/card_tokens` e titular `APRO-CHOK`, o pedido voltou `processed/accredited` **sem** desafio, e `OTHE-CHNO` voltou 402 `rejected_by_issuer`. O nó `transaction_security` é aceito e ecoado, mas o desafio só aparece com o token gerado pelo SDK JS no navegador. Validar o iframe é trabalho da Fase 3, no navegador.

## Ainda aberto (precisa de webhook real ou navegador)

| # | Incógnita | Plano |
|---|---|---|
| 2 | Manifest do `x-signature` | **Provado em 01/dez/2026**, com entregas reais nos dois modos. Cabeçalho `x-signature: ts=<segundos>,v1=<hex>`, `x-request-id` em outro cabeçalho, `data.id` na query. HMAC-SHA256 de `id:<data.id>;request-id:<x-request-id>;ts:<ts>;` com o segredo **do modo** (teste e produção têm segredos diferentes; o do modo errado não bate). **O `data.id` entra em minúsculas**: no tópico `order` o id chega `ORDTST…` e só bateu minúsculo; no `payment` (numérico) tanto faz. Sem `request-id` e `ts.corpo` não bateram. Entrega de Order: `type=order` e `data.id`/`data.external_reference` na query (PHP vira `data_id` e `data_external_reference`: ler a query crua), User-Agent `MercadoPago WebHook v1.0 order`, corpo com `action` (`order.processed`, `order.action_required`…) e `data` com resumo do pedido (`status`, `status_detail`, `external_reference`, `total_amount`, `total_paid_amount`, `transactions.payments[]`). A entrega sai logo após criar o pedido (cartão aprovado e Pix), sem precisar de pagamento. O simulador só manda `payment.updated`. Mesmo assim o plugin reconsulta `GET /v1/orders/{id}` antes de agir. |
| 3 | Device ID | Não consta na documentação da Orders. Testar o cartão no navegador (Fase 3) com e sem o `x-meli-session-id`. |
| 4 | Brick x MercadoPago.js | Decidir na Fase 3. A doc da Orders usa o Card Payment Brick; campos seguros próprios dão mais controle visual, o Brick traz 3DS e validações prontas. |
| 6 | IPN | Tratar só Webhooks (tópico Order). |
| — | `charged_back` | Não reproduzível no sandbox; implementar por documentação e cobrir com teste de mapa de status. |

## Fase 3 (cartão): medido no navegador em 01/dez/2026

Site de teste, página "pagar pedido" do WooCommerce, MercadoPago.js v2 (`cardForm` com campos seguros), Brave via Playwright.

- **Campos seguros exigem `DIV` (ou `INPUT`).** `SPAN` dá `wrong HTML Element type: expected INPUT or DIV`. E `<div>` dentro de `<p>` fecha o `<p>` e quebra o layout: as linhas do formulário são `<div>`.
- **O SDK recusa um segundo `cardForm` enquanto o primeiro existe** (`Cardform already instantiated. Returning existing instance...`) e a segunda chamada nunca dispara `onFormMounted`. O checkout clássico monta no `ready` e de novo em `payment_method_selected`: a montagem em andamento é guardada em `pending` e reaproveitada.
- **Aprovado (titular `APRO`, Visa de teste 4235 6477 2802 5682):** pedido `processed/accredited`, 1 parcela, `on-hold`/`pending` → `processing`, e-mail de pagamento confirmado. O Mastercard 5031 4332 1540 6351 não foi reconhecido pela conta de teste (sem bandeira, sem token): usar o Visa.
- **Recusado (titular `OTHE`):** 402 com `data`, pedido `failed`, aviso genérico "O pagamento não foi aprovado...", tentativa sobe para 2.
- **Nova tentativa no mesmo pedido** com cartão aprovado: chave de idempotência nova, metas da recusa limpas, pedido `processing`.
- **Reembolso** parcial (R$ 10) e do restante (R$ 59,90) pelo `process_refund`: ordem `refunded/refunded`, meta `META_REFUNDED` = 6990.
- **Parcelas:** a conta de teste só oferece 1x (6x dá 400 `invalid_transaction_amount`).
- **Device id:** o plugin envia `X-meli-session-id` (valor de `MP_DEVICE_SESSION_ID`) e a Orders aceitou sem erro; não há como provar que o antifraude o usou no sandbox.
- **3DS:** com `three_ds=on_fraud_risk` e titular `APRO-CHOK`, token do SDK, o pedido aprovou direto, sem desafio. **Iframe do desafio ainda não validado** (precisa do cartão de teste de 3DS da documentação, ou conta de produção).
- **Em aberto:** checkout em blocos (o site de teste usa o checkout clássico em etapas do WooFlow Checkout, que não monta o formulário de pagamento do WooCommerce; a página de pagar pedido é o caminho testado).

### Cartão no WooFlow Checkout (em etapas): medido em 01/dez/2026

- O gateway aparece como aba na etapa 4 (Pagamento); o `cardForm` já fica montado (`data-wfmp-mounted=1`) antes da aba ser aberta e continua válido depois.
- APRO (Visa 4235 6477 2802 5682, 1x): pedido `processing`, nota "pagamento confirmado", retirada agendada preservada.
- OTHE: pedido `failed`, aviso "O pagamento não foi aprovado. Use outro cartão ou outra forma de pagamento." no topo. O WooFlow Checkout recarrega e volta à etapa 1 com os dados preenchidos (comportamento do checkout, não do gateway).
- Detalhe de teste: a retirada exige data e horário (dois cliques) antes de liberar a etapa 4.

## Boleto: medido em 01/dez/2026 (sandbox)

- Corpo: `payment_method {id:"boleto", type:"ticket"}`; `expiration_time` em duração ISO (`P3D`).
- `payer` **exige** `identification` (CPF/CNPJ) e `address` completo (`zip_code` com 8 dígitos, `street_name`, `street_number` ou "S/N", `neighborhood`, `city`, `state` com 2 letras). Sem eles a Orders recusa.
- Resposta: `status: action_required`, `status_detail: waiting_payment`. No pagamento: `date_of_expiration`, `reference_id` e, em `payment_method`: `ticket_url`, `barcode_content`, `digitable_line`, `reference`, `verification_code`.
- Valor mínimo: R$ 4,00 (R$ 3,00 foi recusado).
- Vencimento: até 28 dias passam; 29 dias ou mais dão `processing_error` (a doc diz 30). O plugin limita a 25. A data é arredondada para o próximo dia útil e vai até 23:59 de Brasília.
- Plugin: `WFMP_Payload::boleto()`, `WFMP_Customer::boleto_address()`, `WFMP_Gateway_Boleto::process_payment()`. Pedido fica `on-hold`; o cron `wfmp_pix_expiry` consulta 3 dias depois do vencimento (consulta antes de cancelar, como no Pix).
- Validado no WooFlow Checkout em etapas (pedido 18259): `on-hold`, linha digitável, link e vencimento na página de obrigado. Sem CPF o plugin recusa antes de chamar a API.
