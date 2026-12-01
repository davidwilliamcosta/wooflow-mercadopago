<?php
/** php scripts/test-api.php — montagem de requisição, idempotência e erros do cliente da API. */
require __DIR__ . '/bootstrap-test.php';

class WFMP_Logger { public static function log( $m, $l = 'info' ) {} }
require dirname( __DIR__ ) . '/includes/class-api.php';

function resp( int $code, $body ): array {
	return array( 'response' => array( 'code' => $code ), 'body' => is_string( $body ) ? $body : json_encode( $body ) );
}

echo "valores\n";
check( 'to_cents 100.50', WFMP_API::to_cents( '100.50' ), 10050 );
check( 'to_cents arredonda 19.99', WFMP_API::to_cents( 19.99 ), 1999 );
check( 'format_amount', WFMP_API::format_amount( 10050 ), '100.50' );
check( 'format_amount 5 centavos', WFMP_API::format_amount( 5 ), '0.05' );

echo "idempotência\n";
check( 'chave', WFMP_API::idempotency_key( 123, 'pix' ), 'mp.123.pix.1' );
check( 'tentativa sobe', WFMP_API::idempotency_key( 123, 'card', 3 ), 'mp.123.card.3' );
check( 'tentativa mínima 1', WFMP_API::idempotency_key( 123, 'pix', 0 ), 'mp.123.pix.1' );
check( 'tipo é limpo', WFMP_API::idempotency_key( 1, 'Pix/../x' ), 'mp.1.pixx.1' );
check( 'cabe em 128', strlen( WFMP_API::idempotency_key( PHP_INT_MAX, str_repeat( 'a', 500 ), 999 ) ) <= 128, true );

echo "requisição\n";
$seen = array();
WFMP_API::$transport = function ( $method, $url, $args ) use ( &$seen ) {
	$seen = compact( 'method', 'url', 'args' );
	return resp( 201, array( 'id' => 'ORD01', 'status' => 'action_required' ) );
};
$api = new WFMP_API( '  APP_USR-token  ' );
$out = $api->create_order( array( 'type' => 'online', 'total_amount' => '10.00' ), 'mp.9.pix.1' );
check( 'POST /v1/orders', $seen['method'] . ' ' . $seen['url'], 'POST https://api.mercadopago.com/v1/orders' );
check( 'Bearer sem espaços sobrando', $seen['args']['headers']['Authorization'], 'Bearer APP_USR-token' );
check( 'X-Idempotency-Key', $seen['args']['headers']['X-Idempotency-Key'], 'mp.9.pix.1' );
check( 'corpo JSON', $seen['args']['body'], '{"type":"online","total_amount":"10.00"}' );
check( 'resposta decodificada', $out['id'], 'ORD01' );

$api->get_order( 'ORD01' );
check( 'GET sem corpo nem idempotência', array( $seen['method'], isset( $seen['args']['body'] ), isset( $seen['args']['headers']['X-Idempotency-Key'] ) ), array( 'GET', false, false ) );
check( 'GET url', $seen['url'], 'https://api.mercadopago.com/v1/orders/ORD01' );

$api->refund_order( 'ORD01', array(), 'mp.9.refund.1' );
check( 'refund url', $seen['url'], 'https://api.mercadopago.com/v1/orders/ORD01/refund' );

$threw = null;
try { $api->get_order( '../../users/me' ); } catch ( WFMP_Exception $e ) { $threw = $e; }
check( 'id de pedido inválido não vira caminho', $threw instanceof WFMP_Exception, true );

$threw = null;
try { ( new WFMP_API( '' ) )->me(); } catch ( WFMP_Exception $e ) { $threw = $e; }
check( 'sem token não chama a API', $threw instanceof WFMP_Exception, true );

echo "erros\n";
WFMP_API::$transport = fn() => resp( 401, array( 'message' => 'invalid token' ) );
try { $api->me(); } catch ( WFMP_Exception $e ) { $err = $e; }
check( '401 mensagem de credencial', str_contains( $err->getMessage(), 'recusou a credencial' ), true );
check( '401 status', $err->http_status(), 401 );
check( '401 não é recusa de pagamento', $err->is_declined(), false );

WFMP_API::$transport = fn() => resp( 402, array( 'errors' => array( array( 'code' => 'failed', 'message' => 'Pagamento recusado', 'details' => array( 'cc_rejected_other_reason' ) ) ) ) );
try { $api->create_order( array(), 'k' ); } catch ( WFMP_Exception $e ) { $err = $e; }
check( '402 é recusa', $err->is_declined(), true );
check( '402 lê errors[0]', $err->getMessage(), 'O Mercado Pago recusou a operação: Pagamento recusado (cc_rejected_other_reason)' );

WFMP_API::$transport = fn() => resp( 402, array( 'errors' => array( array( 'message' => 'x' ) ), 'data' => array( 'id' => 'ORD1', 'status' => 'failed' ) ) );
try { $api->create_order( array(), 'k' ); } catch ( WFMP_Exception $e ) { $err = $e; }
check( '402 guarda o pedido devolvido', $err->data(), array( 'id' => 'ORD1', 'status' => 'failed' ) );

WFMP_API::$transport = fn() => resp( 400, array( 'message' => 'bad request' ) );
try { $api->me(); } catch ( WFMP_Exception $e ) { $err = $e; }
check( 'forma antiga message', $err->getMessage(), 'O Mercado Pago recusou a operação: bad request' );

WFMP_API::$transport = fn() => resp( 500, 'não é json' );
try { $api->me(); } catch ( WFMP_Exception $e ) { $err = $e; }
check( 'corpo que não é JSON', $err->getMessage(), 'O Mercado Pago recusou a operação.' );

WFMP_API::$transport = fn() => new WP_Error( 'http_request_failed', 'timeout' );
try { $api->me(); } catch ( WFMP_Exception $e ) { $err = $e; }
check( 'falha de transporte', str_contains( $err->getMessage(), 'Não foi possível falar' ), true );

echo "credencial salva\n";
check( 'sem option', WFMP_API::account_token(), '' );
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings'] = array( 'access_token' => ' APP_USR-x ', 'environment' => 'production' );
check( 'access_token salvo', WFMP_API::account_token(), 'APP_USR-x' );
check( 'ambiente produção', WFMP_API::environment(), 'production' );
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings']['environment'] = 'qualquer';
check( 'ambiente inválido vira teste', WFMP_API::environment(), 'sandbox' );

echo "segredo do webhook por modo\n";
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings'] = array( 'environment' => 'sandbox', 'webhook_secret_test' => ' seg-teste ', 'webhook_secret_prod' => 'seg-prod' );
check( 'teste usa o segredo de teste', WFMP_API::webhook_secret(), 'seg-teste' );
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings']['environment'] = 'production';
check( 'produção usa o de produção', WFMP_API::webhook_secret(), 'seg-prod' );
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings'] = array( 'environment' => 'production', 'webhook_secret_test' => 'so-teste' );
check( 'produção sem o seu não cai no de teste', WFMP_API::webhook_secret(), '' );

echo "corpo e cancelamento\n";
$sent = null;
WFMP_API::$transport = function ( $method, $url, $args ) use ( &$sent ) { $sent = array( $method, $url, $args['body'] ?? null ); return resp( 200, array( 'id' => 'ORD1', 'status' => 'canceled' ) ); };
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings'] = array( 'access_token' => 'APP_USR-x' );
WFMP_API::account()->cancel_order( 'ORD1', 'k' );
check( 'cancelar é POST em /cancel', array( $sent[0], $sent[1] ), array( 'POST', 'https://api.mercadopago.com/v1/orders/ORD1/cancel' ) );
check( 'corpo vazio vai como {}', $sent[2], '{}' );

finish();
