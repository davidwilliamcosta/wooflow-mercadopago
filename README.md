# WooFlow Pagamentos para Mercado Pago

Cartão, Pix e boleto no WooCommerce pela **API de pedidos (Orders)** do Mercado Pago, com configuração completa no painel WooFlow (contrato `wfa_payment_providers` v1). Sem o painel, configura-se pela tela do WooCommerce.

**Estado: 0.1.0, Fase 1 (esqueleto e contrato).** Os três métodos aparecem na lista e na gaveta do painel, mas **ainda não cobram** (`is_available()` é falso até a fase de cada um). Plano e fases: `docs/PLANO-wooflow-mercadopago.md` no repositório `wooflow-admin`.

## Ids e convivência com o plugin oficial

- Gateways: `dw_mercadopago` (cartão, dono das credenciais), `dw_mercadopago_pix`, `dw_mercadopago_boleto`.
- Nunca usar o prefixo `woo-mercado-pago-`: é do plugin oficial e é por ele que o painel o reconhece.
- Metas de pedido com prefixo `_mercadopago_` (o oficial usa `_mp_*`). Os dois plugins convivem; o diagnóstico avisa se os dois estiverem ligados no checkout.

## Testes puros (sem WordPress, sem rede)

```
php scripts/test-logger.php
php scripts/test-api.php
```

## Fases

0. Spike de API com a conta de teste (fecha as incógnitas da Orders; pré-requisito dos gateways).
1. Esqueleto + contrato (**esta**).
2. Pix. 3. Cartão (tokenização, 3DS, blocos). 4. Boleto. 5. Endurecimento e release.

> Plugin independente. Usa a API pública do Mercado Pago e não tem vínculo, aval ou parceria com o Mercado Pago ou com o Mercado Libre. "Mercado Pago" é marca de seus titulares.
