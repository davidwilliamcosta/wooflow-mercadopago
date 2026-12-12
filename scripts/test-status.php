<?php
/** php scripts/test-status.php — mapa de status da Orders, valores pagos/reembolsados e payload. */
require __DIR__ . '/bootstrap-test.php';

class WFMP_Logger { public static function log( $m, $l = 'info' ) {} }
require dirname( __DIR__ ) . '/includes/class-api.php';
require dirname( __DIR__ ) . '/includes/class-status.php';
require dirname( __DIR__ ) . '/includes/class-payload.php';

function st( string $status, string $detail = '' ): string {
	return WFMP_Status::state( array( 'status' => $status, 'status_detail' => $detail ) );
}

echo "estado\n";
check( 'processed/accredited', st( 'processed', 'accredited' ), 'paid' );
check( 'processed/partially_refunded', st( 'processed', 'partially_refunded' ), 'paid' );
check( 'processed sem detalhe conhecido', st( 'processed', 'x' ), 'pending' );
check( 'Pix aguardando', st( 'action_required', 'waiting_transfer' ), 'pending' );
check( 'desafio 3DS', st( 'action_required', 'pending_challenge' ), 'pending' );
check( 'waiting_retry não muda nada', st( 'action_required', 'waiting_retry' ), 'ignore' );
check( 'processing', st( 'processing', 'in_process' ), 'pending' );
check( 'created', st( 'created' ), 'pending' );
check( 'failed', st( 'failed', 'x' ), 'failed' );
check( 'canceled', st( 'canceled', 'canceled' ), 'cancelled' );
check( 'expired', st( 'expired', 'expired' ), 'cancelled' );
check( 'refunded', st( 'refunded', 'refunded' ), 'refunded' );
check( 'charged_back', st( 'charged_back' ), 'chargeback' );
check( 'desconhecido', st( 'banana' ), 'ignore' );
check( 'maiúsculas', st( 'PROCESSED', 'ACCREDITED' ), 'paid' );

echo "reembolso\n";
$refunds = array( 'transactions' => array( 'refunds' => array(
	array( 'id' => 'REF1', 'amount' => '5.00', 'status' => 'processed' ),
	array( 'id' => 'REF2', 'amount' => '2.50', 'status' => 'processed' ),
	array( 'id' => 'REF3', 'amount' => '9.00', 'status' => 'failed' ),
) ) );
check( 'soma só os processados', WFMP_Status::refunded_cents( $refunds ), 750 );
check( 'último id de reembolso processado ignora failed', WFMP_Status::latest_refund_id( $refunds ), 'REF2' );
$fallback = array( 'transactions' => array( 'payments' => array( array( 'refunded_amount' => '5.00' ) ) ) );
check( 'sem lista usa refunded_amount', WFMP_Status::refunded_cents( $fallback ), 500 );
check( 'sem lista devolve id vazio', WFMP_Status::latest_refund_id( $fallback ), '' );
check( 'sem nada', WFMP_Status::refunded_cents( array() ), 0 );

echo "valor pago\n";
check( 'total_paid_amount', WFMP_Status::paid_cents( array( 'total_paid_amount' => '19.99' ) ), 1999 );
check( 'soma paid_amount', WFMP_Status::paid_cents( array( 'transactions' => array( 'payments' => array( array( 'paid_amount' => '10.00' ), array( 'paid_amount' => '0.50' ) ) ) ) ), 1050 );
check( 'não pago', WFMP_Status::paid_cents( array( 'total_paid_amount' => '0.00' ) ), 0 );

echo "impressão do estado\n";
check( 'fingerprint', WFMP_Status::fingerprint( array( 'status' => 'Processed', 'status_detail' => 'Accredited' ) ), 'processed/accredited' );

echo "duração ISO\n";
check( '30 min', WFMP_API::iso_duration( 30 ), 'PT30M' );
check( '90 min', WFMP_API::iso_duration( 90 ), 'PT1H30M' );
check( '1 hora', WFMP_API::iso_duration( 60 ), 'PT1H' );
check( '1 dia', WFMP_API::iso_duration( 1440 ), 'P1D' );
check( '1 dia e 2 h', WFMP_API::iso_duration( 1560 ), 'P1DT2H' );
check( '30 dias', WFMP_API::iso_duration( 43200 ), 'P30D' );
check( 'mínimo 1', WFMP_API::iso_duration( 0 ), 'PT1M' );

echo "payload Pix\n";
$payer = array( 'email' => 'a@b.co', 'first_name' => 'Ana' );
$p     = WFMP_Payload::pix( 321, 1999, $payer, 1440 );
check( 'type', $p['type'], 'online' );
check( 'modo', $p['processing_mode'], 'automatic' );
check( 'total', $p['total_amount'], '19.99' );
check( 'soma dos pagamentos = total', $p['transactions']['payments'][0]['amount'], $p['total_amount'] );
check( 'referência é o id do pedido', $p['external_reference'], '321' );
check( 'método', $p['transactions']['payments'][0]['payment_method'], array( 'id' => 'pix', 'type' => 'bank_transfer' ) );
check( 'validade', $p['transactions']['payments'][0]['expiration_time'], 'P1D' );
check( 'payer', $p['payer'], $payer );
check( 'validade abaixo do mínimo sobe a 30', WFMP_Payload::pix( 1, 100, $payer, 5 )['transactions']['payments'][0]['expiration_time'], 'PT30M' );
check( 'validade acima do máximo cai a 30 dias', WFMP_Payload::pix( 1, 100, $payer, 99999 )['transactions']['payments'][0]['expiration_time'], 'P30D' );

echo "payload reembolso\n";
check( 'corpo', WFMP_Payload::refund( 'PAY1', 500 ), array( 'transactions' => array( array( 'id' => 'PAY1', 'amount' => '5.00' ) ) ) );

finish();
