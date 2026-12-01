<?php
/** php scripts/test-webhook.php — assinatura x-signature, manifesto e leitura da query crua. */
require __DIR__ . '/bootstrap-test.php';

class WFMP_Logger { public static function log( $m, $l = 'info' ) {} }
class WFMP_API { public static function webhook_secret(): string { return ''; } }
require dirname( __DIR__ ) . '/includes/class-webhook.php';

// Segredo sintético: o real nunca entra no repositório.
$secret     = 'segredo-sintetico-de-teste';
$request_id = '2c987b17-f01e-4e40-89b4-534fd19abe00';
$ts         = '1796121086';
$data_id    = 'ORDTST01M8RK1BEJQAV01NA1ZTPJKGYP';

function sign( string $secret, string $data_id, string $request_id, string $ts ): string {
	return 'ts=' . $ts . ',v1=' . hash_hmac( 'sha256', 'id:' . strtolower( $data_id ) . ';request-id:' . $request_id . ';ts:' . $ts . ';', $secret );
}

echo "manifesto\n";
check( 'id em minúsculas', WFMP_Webhook::manifest( 'ORDABC', 'req-1', '10' ), 'id:ordabc;request-id:req-1;ts:10;' );

echo "assinatura\n";
$good = sign( $secret, $data_id, $request_id, $ts );
check( 'válida (id vem em maiúsculas)', WFMP_Webhook::verify( $secret, $good, $request_id, $data_id ), true );
check( 'válida com id já em minúsculas', WFMP_Webhook::verify( $secret, $good, $request_id, strtolower( $data_id ) ), true );
check( 'segredo errado', WFMP_Webhook::verify( 'outro', $good, $request_id, $data_id ), false );
check( 'id adulterado', WFMP_Webhook::verify( $secret, $good, $request_id, $data_id . 'X' ), false );
check( 'request-id adulterado', WFMP_Webhook::verify( $secret, $good, 'outro-id', $data_id ), false );
check( 'ts adulterado', WFMP_Webhook::verify( $secret, str_replace( $ts, '1796121087', $good ), $request_id, $data_id ), false );
check( 'cabeçalho todo em maiúsculas não é o formato', WFMP_Webhook::verify( $secret, strtoupper( $good ), $request_id, $data_id ), false );
check( 'sem cabeçalho', WFMP_Webhook::verify( $secret, '', $request_id, $data_id ), false );
check( 'sem segredo', WFMP_Webhook::verify( '', $good, $request_id, $data_id ), false );
check( 'sem request-id', WFMP_Webhook::verify( $secret, $good, '', $data_id ), false );
check( 'sem data.id', WFMP_Webhook::verify( $secret, $good, $request_id, '' ), false );
check( 'ts não numérico', WFMP_Webhook::verify( $secret, 'ts=abc,v1=' . str_repeat( 'a', 64 ), $request_id, $data_id ), false );
check( 'v1 vazio', WFMP_Webhook::verify( $secret, 'ts=' . $ts . ',v1=', $request_id, $data_id ), false );
check( 'espaços após a vírgula', WFMP_Webhook::verify( $secret, str_replace( ',v1', ', v1', $good ), $request_id, $data_id ), true );

echo "cabeçalho\n";
check( 'parse', WFMP_Webhook::parse_signature( 'ts=1,v1=AbC' ), array( '1', 'abc' ) );
check( 'parse lixo', WFMP_Webhook::parse_signature( 'lixo' ), array( '', '' ) );

echo "query crua\n";
$q = WFMP_Webhook::parse_query( 'data.id=ORD1&type=order&wc-api=dw_mercadopago_webhook' );
check( 'data.id mantém o ponto', $q['data.id'] ?? null, 'ORD1' );
check( 'type', $q['type'] ?? null, 'order' );
check( 'valor codificado', WFMP_Webhook::parse_query( 'a=b%20c' )['a'], 'b c' );
check( 'primeira ocorrência vence', WFMP_Webhook::parse_query( 'data.id=A&data.id=B' )['data.id'], 'A' );
check( 'vazia', WFMP_Webhook::parse_query( '' ), array() );

finish();
