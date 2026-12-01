<?php
/** php scripts/test-card.php — payload do cartão, device id, mensagens de recusa e leitura do desafio 3DS. */
require __DIR__ . '/bootstrap-test.php';

class WFMP_Logger { public static function log( $m, $l = 'info' ) {} }
function wp_unslash( $v ) { return $v; }
require dirname( __DIR__ ) . '/includes/class-api.php';
require dirname( __DIR__ ) . '/includes/class-status.php';
require dirname( __DIR__ ) . '/includes/class-payload.php';
require dirname( __DIR__ ) . '/includes/class-messages.php';

$payer = array( 'email' => 'a@b.co', 'identification' => array( 'type' => 'CPF', 'number' => '12345678909' ) );

echo "payload cartão\n";
$p  = WFMP_Payload::card( 77, 12345, $payer, 'tok_abc', 'visa', 'credit_card', 3, 'never' );
$pm = $p['transactions']['payments'][0]['payment_method'];
check( 'total', $p['total_amount'], '123.45' );
check( 'soma = total', $p['transactions']['payments'][0]['amount'], '123.45' );
check( 'referência', $p['external_reference'], '77' );
check( 'método', $pm, array( 'id' => 'visa', 'type' => 'credit_card', 'token' => 'tok_abc', 'installments' => 3 ) );
check( 'sem 3DS não manda config', isset( $p['config'] ), false );
$p3 = WFMP_Payload::card( 77, 12345, $payer, 't', 'master', 'credit_card', 1, 'on_fraud_risk' );
check( '3DS por risco', $p3['config']['online']['transaction_security'], array( 'validation' => 'on_fraud_risk', 'liability_shift' => 'required' ) );
$pd = WFMP_Payload::card( 77, 1000, $payer, 't', 'debvisa', 'debit_card', 6, 'never' );
check( 'débito vai em 1x', $pd['transactions']['payments'][0]['payment_method']['installments'], 1 );
check( 'tipo desconhecido vira crédito', WFMP_Payload::card( 1, 100, $payer, 't', 'visa', 'x', 1 )['transactions']['payments'][0]['payment_method']['type'], 'credit_card' );
check( 'parcela mínima 1', WFMP_Payload::card( 1, 100, $payer, 't', 'visa', 'credit_card', 0 )['transactions']['payments'][0]['payment_method']['installments'], 1 );

echo "device id\n";
$seen = array();
WFMP_API::$transport = function ( $method, $url, $args ) use ( &$seen ) {
	$seen = $args;
	return array( 'response' => array( 'code' => 201 ), 'body' => '{"id":"O1","status":"processed"}' );
};
$api = new WFMP_API( 'APP_USR-x' );
$api->create_order( array( 'type' => 'online' ), 'k1', 'armor-123_ABC' );
check( 'cabeçalho do dispositivo', $seen['headers']['X-meli-session-id'] ?? null, 'armor-123_ABC' );
$api->create_order( array( 'type' => 'online' ), 'k1', 'a b;<script>' );
check( 'caracteres estranhos saem', $seen['headers']['X-meli-session-id'] ?? null, 'abscript' );
$api->create_order( array( 'type' => 'online' ), 'k1' );
check( 'sem dispositivo, sem cabeçalho', isset( $seen['headers']['X-meli-session-id'] ), false );
$api->create_order( array( 'type' => 'online' ), 'k1', str_repeat( 'a', 400 ) );
check( 'identificador gigante é ignorado', isset( $seen['headers']['X-meli-session-id'] ), false );

echo "mensagens de recusa\n";
check( 'sem limite', WFMP_Messages::decline( 'cc_rejected_insufficient_amount' ), 'O cartão não tem limite suficiente. Use outro cartão ou outra forma de pagamento.' );
check( 'número', WFMP_Messages::decline( 'CC_REJECTED_BAD_FILLED_CARD_NUMBER' ), 'Confira o número do cartão.' );
$generic = 'O pagamento não foi aprovado. Use outro cartão ou outra forma de pagamento.';
check( 'risco não revela o motivo', WFMP_Messages::decline( 'cc_rejected_high_risk' ), $generic );
check( 'lista negra igual ao risco', WFMP_Messages::decline( 'cc_rejected_blacklist' ), $generic );
check( 'desconhecido é genérico', WFMP_Messages::decline( 'algo_novo' ), $generic );
check( 'vazio é genérico', WFMP_Messages::decline( '' ), $generic );
check( 'parcelas dentro do máximo', WFMP_Messages::clamp_installments( '6', 12 ), 6 );
check( 'parcelas acima do máximo', WFMP_Messages::clamp_installments( 24, 6 ), 6 );
check( 'parcelas abaixo de 1', WFMP_Messages::clamp_installments( 0, 6 ), 1 );
check( 'máximo absurdo é cortado em 24', WFMP_Messages::clamp_installments( 99, 99 ), 24 );

echo "detalhe e desafio 3DS\n";
$challenge = array(
	'status'        => 'action_required',
	'status_detail' => 'pending_challenge',
	'transactions'  => array( 'payments' => array( array(
		'status_detail'  => 'pending_challenge',
		'payment_method' => array( 'id' => 'visa', 'transaction_security' => array( 'url' => 'https://acs.example/challenge?x=1' ) ),
	) ) ),
);
check( 'url do desafio', WFMP_Status::challenge_url( $challenge ), 'https://acs.example/challenge?x=1' );
check( 'só HTTPS', WFMP_Status::challenge_url( array( 'transactions' => array( 'payments' => array( array( 'payment_method' => array( 'transaction_security' => array( 'url' => 'http://x.test/' ) ) ) ) ) ) ), '' );
check( 'javascript: não passa', WFMP_Status::challenge_url( array( 'transactions' => array( 'payments' => array( array( 'payment_method' => array( 'transaction_security' => array( 'url' => 'javascript:alert(1)' ) ) ) ) ) ) ), '' );
check( 'sem desafio', WFMP_Status::challenge_url( array( 'status' => 'processed' ) ), '' );
check( 'detalhe do pagamento vence o genérico', WFMP_Status::detail( array( 'status' => 'failed', 'status_detail' => 'failed', 'transactions' => array( 'payments' => array( array( 'status_detail' => 'cc_rejected_bad_filled_date' ) ) ) ) ), 'cc_rejected_bad_filled_date' );
check( 'detalhe do pedido quando o pagamento não traz', WFMP_Status::detail( array( 'status' => 'failed', 'status_detail' => 'CC_REJECTED_OTHER_REASON' ) ), 'cc_rejected_other_reason' );
check( 'desafio pendente é pending', WFMP_Status::state( $challenge ), 'pending' );
check( 'falha do desafio é failed', WFMP_Status::state( array( 'status' => 'failed', 'status_detail' => 'cc_rejected_3ds_challenge' ) ), 'failed' );

finish();
