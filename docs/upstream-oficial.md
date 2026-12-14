# Acompanhamento do plugin oficial do Mercado Pago

Repositório oficial: https://github.com/mercadopago/cart-woocommerce (ramo `main`, versões publicadas como "Release vX.Y.Z").

O WooFlow Pagamentos para Mercado Pago não é fork do oficial: é implementação própria sobre a API Orders. Por isso cada versão oficial é lida procurando o que vale também aqui (cartão, Pix, boleto, webhook, reembolso, logs, documentos do Brasil, compatibilidade com WordPress, WooCommerce e PHP). Checkout Pro, Fast Payments, assinaturas, checkout em blocos e meios de outros países ficam de fora.

ÚLTIMA VERSÃO CONFERIDA: 8.11.1 (12/12/2026)

## Checagem de 01/12/2026 (8.9.0 até 8.11.0)

Versões lidas: 8.9.0 a 8.9.7, 8.10.0 a 8.10.4 e 8.11.0 (publicada em 01/12/2026). O oficial declara WordPress testado até 7.1.5.

### Aplicável (gerou o prompt `prompts/2026-12-01-upstream-8.11.0.md`)

1. CNPJ alfanumérico (oficial 8.9.0). A Receita emite CNPJ com letras desde 31/07/2026. O plugin descarta tudo que não é dígito (`WFMP_Customer::tax_id_from_order`, `checkoutDocument()` em `assets/js/card-form.js`) e o `is_valid_cnpj` só calcula com números. Um comprador com CNPJ novo fica sem documento no cartão e não consegue gerar boleto. Prioridade alta.
2. Confirmação e reembolso repetidos (oficial 8.10.4 e 8.11.0: Pix concluído mais de uma vez, reembolso contado duas vezes, reembolso sem par duplicando o anterior). Aqui `WFMP_Sync::apply` roda pelo webhook, pela consulta da página de obrigado e pela reconciliação, sem trava entre eles. Duas execuções simultâneas podem gerar duas notas "pagamento confirmado", e-mails repetidos e dois reembolsos no WooCommerce para o mesmo valor. Prioridade média alta.
3. Nota de reembolso com o número do reembolso (oficial 8.11.0). A nota atual traz só o valor. Prioridade baixa.
4. Log quando outro plugin troca o sistema de log do WooCommerce (oficial 8.11.0). `WFMP_Logger` chama `->log()` sem conferir a interface nem capturar erro. Prioridade baixa.
5. Máscara de log para o CNPJ alfanumérico (decorre do item 1; oficial 8.9.3, 8.9.4 e 8.9.7 reforçaram a limpeza de credenciais nos logs). Prioridade baixa.

### Já coberto aqui

- Consulta do Pix restrita ao dono do pedido (oficial 8.9.1): já exige `order_key` com `hash_equals` e tem trava de 10 s.
- Status pendente ou recusado chegando para pedido já pago (oficial 8.11.0): o plugin já ignora sem mudar o status.
- Endereço do boleto travando outros meios no pagamento de pedido existente (oficial 8.11.0): a validação do endereço só roda no `process_payment` do boleto.
- Credenciais fora dos logs (oficial 8.9.3, 8.9.4, 8.9.7): `WFMP_Logger::redact()` já cobre token, CVV, CPF, CNPJ numérico, e-mail e cartão.
- Parcela sempre enviada e titular obrigatório (oficial 8.9.2 e 8.10.1): o formulário já recusa parcela vazia e usa o campo seguro do titular.

### Não se aplica

Checkout Pro, Fast Payments, Mercado Crédito, assinaturas do WooCommerce Subscriptions, traduções de outros países, Paycash, PSE, FunnelKit e Divi, conversão de moeda, comissões.

### Oportunidade para o roteiro (não é correção)

- Pix via Open Finance (oficial 8.10.1 a 8.10.3): pagamento a partir de conta bancária já ligada ao Mercado Pago, com confirmação por notificação e reembolso sincronizado. Vale estudar se a API Orders expõe esse fluxo antes de planejar.

## Checagem de 12/12/2026 (8.11.1)

Versão lida: 8.11.1 (publicada em 08/12/2026). O changelog foi lido na página do plugin em wordpress.org, porque a página da release no GitHub ficou bloqueada pelo limite de buscas e as listas de commits e releases do GitHub vieram de cópia guardada em 02/12. Nenhum commit fora de release foi visto depois da 8.11.0, mas isso não pôde ser confirmado com leitura atual. O oficial segue com WordPress testado até 7.1.5 e PHP 7.4 ou superior.

Pendência anterior: o prompt `prompts/2026-12-01-upstream-8.11.0.md` ainda não foi aplicado. O código continua na 0.5.0, `WFMP_Customer::tax_id_from_order` e `checkoutDocument()` ainda descartam letras do documento com `\D`, `WFMP_Sync::apply` não tem trava por pedido e `WFMP_Logger::log` chama `->log()` sem conferir a interface.

### Aplicável (gerou o prompt `prompts/2026-12-12-upstream-8.11.1.md`)

1. Cancelamento que atinge pedido com pagamento aprovado (oficial 8.11.1). Aqui o evento `cancelled` já não mexe em pedido pago e a expiração do Pix consulta a API antes de cancelar. O caso aberto é o inverso: quando o pedido do WooCommerce é cancelado pela loja, por outro plugin ou pelo cancelamento automático de pedidos não pagos, o plugin não cancela a cobrança na Orders, e o Pix ou boleto continua pagável. Se o pagamento for aprovado depois, `WFMP_Sync::apply_paid` chama `payment_complete()` como em qualquer pedido: o pedido sai de cancelado para processando, o estoque baixa de novo e a nota diz apenas "pagamento confirmado", sem aviso de que o pedido estava cancelado. Prioridade média.

### Já coberto aqui

- Pedido pago não é cancelado por notificação de cancelamento: o `case 'cancelled'` em `WFMP_Sync::apply` exige `! $order->is_paid()`.
- Expiração do Pix sem cancelamento às cegas: `WFMP_Pix_Expiry` consulta a Orders antes de cancelar e tenta de novo em 10 minutos se a API falhar.

### Não se aplica

- Motivo de falha do cartão salvo quando o Fast Payments pede o código de segurança (Fast Payments e cartões salvos não existem no WooFlow).
- PW WooCommerce Gift Cards cobrando só o restante e tentativa repetida com vale presente (Checkout Pro, Wallet Button e Checkout Credits).
- Indicador de carregamento do cartão esperando os meios salvos depois do e-mail (o formulário do WooFlow não carrega meios salvos).

### Oportunidade para o roteiro (não é correção)

- Nada novo nesta versão. Segue valendo o estudo do Pix via Open Finance anotado em 01/12/2026.
