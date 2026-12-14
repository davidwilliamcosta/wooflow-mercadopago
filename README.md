# WooFlow Pagamentos para Mercado Pago

Cartão, Pix e boleto no WooCommerce pela **API de pedidos (Orders)** do Mercado Pago, com configuração completa no painel WooFlow (contrato `wfa_payment_providers` v1). Sem o painel, configura-se pela tela do WooCommerce.

**Estado: 0.6.1, Fases 1 a 4 prontas, opt-in pelo Freemius (id 47200) e atualizações pelas releases do GitHub** (cartão, Pix e boleto cobram pela Orders). Falta a revisão final e o lançamento. Plano e fases: `docs/PLANO-wooflow-mercadopago.md` no repositório `wooflow-admin`; medições da API em `docs/api-orders-notas.md`.

## O que faz

- **Cartão** (crédito/débito): campos seguros do Mercado Pago.js, bandeiras aceitas, parcelas, 3DS quando o banco pede, reembolso total e parcial. O CPF/CNPJ vem do checkout (os campos do documento só aparecem se faltar ou se o titular for outra pessoa).
- **Pix**: QR Code e copia e cola, contagem regressiva, confirmação pela página e pelo webhook, cancelamento no vencimento (consulta antes de cancelar).
- **Visual** no mesmo desenho do WooFlow Stone: ícone do método (o mesmo da gaveta do painel) ao lado do título, descrição em destaque e rodapé de segurança.
- **Boleto**: exige CPF/CNPJ e endereço completo, mínimo de R$ 4,00, vencimento de 1 a 25 dias; linha digitável e link na página de obrigado, na conta e no e-mail.
- **Webhook** `orders` com `x-signature` validada (HMAC-SHA256, segredo por ambiente) e sempre reconsultando o pedido na API antes de agir.
- **Reconciliação** de hora em hora: pedido `on-hold` cujo webhook se perdeu é consultado e atualizado (no máximo 20 por rodada, 15 s).
- Funciona com o checkout clássico e o WooFlow Checkout em etapas (não há integração com o checkout em blocos); HPOS declarado.

## Requisitos

PHP 8.1+, WordPress 6.4+, WooCommerce, SSL no site e credenciais de produção ativadas na conta do Mercado Pago.

## Ids e convivência com o plugin oficial

- Gateways: `dw_mercadopago` (cartão, dono das credenciais), `dw_mercadopago_pix`, `dw_mercadopago_boleto`.
- Nunca usar o prefixo `woo-mercado-pago-`: é do plugin oficial e é por ele que o painel o reconhece.
- Metas de pedido com prefixo `_mercadopago_` (o oficial usa `_mp_*`). Os dois plugins convivem; o diagnóstico avisa se os dois estiverem ligados no checkout.

## Testes puros (sem WordPress, sem rede)

```
for t in scripts/test-*.php; do php "$t" | tail -1; done
```

## Empacotar

```
scripts/package.sh   # roda os testes, confere a versão e gera release/wooflow-mercadopago-<versão>.zip
```

## Atualizações

O Freemius não entrega atualização de plugin grátis. Por isso o cabeçalho `Update URI` aponta para este repositório e `WFMP_Updater` (`includes/class-updater.php`) responde ao filtro `update_plugins_github.com`: lê a última release pública (`releases/latest`, sem rascunho nem pré-release), usa como pacote o zip anexado `wooflow-mercadopago-<versão>.zip` e tira os requisitos do `readme.txt` da tag. Cache de 6 h (1 h em caso de erro); "Verificar novamente" em Painel > Atualizações ignora o cache.

Para publicar uma versão: `scripts/package.sh`, tag `v<versão>` e release no GitHub **com o zip anexado** (sem o zip a release é ignorada). Desligar nas lojas: constante `WFMP_DISABLE_UPDATER` ou filtro `wfmp_updater_enabled`.

A atualização automática do WordPress vem ligada: na primeira carga do painel depois de instalar ou atualizar (0.6.1+), o plugin entra em `auto_update_plugins`, uma vez só (marca `wfmp_auto_update_default`). Se o lojista desligar em Plugins, a escolha fica. Se o site desliga atualização automática de plugins por constante ou filtro, nada muda.

Ao desativar o plugin os eventos agendados saem; ao desinstalar (gancho `after_uninstall` do Freemius; `uninstall.php` é proibido com o SDK), também saem as options `dw_mercadopago*` e as metas `_mercadopago_*`.

> Plugin independente. Usa a API pública do Mercado Pago e não tem vínculo, aval ou parceria com o Mercado Pago ou com o Mercado Libre. "Mercado Pago" é marca de seus titulares.
