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
