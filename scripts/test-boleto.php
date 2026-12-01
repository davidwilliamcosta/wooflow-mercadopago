<?php
/** php scripts/test-boleto.php — endereço obrigatório, payload e leitura do boleto. */
require __DIR__ . '/bootstrap-test.php';

class WC_Order {}
function sanitize_text_field( $v ) { return trim( (string) $v ); }
require dirname( __DIR__ ) . '/includes/class-api.php';
require dirname( __DIR__ ) . '/includes/class-status.php';
require dirname( __DIR__ ) . '/includes/class-payload.php';
require dirname( __DIR__ ) . '/includes/class-customer.php';

echo "endereço\n";
$ok = WFMP_Customer::build_address( array(
	'zip' => '01310-100', 'street' => 'Avenida Paulista', 'number' => '1000',
	'neighborhood' => 'Bela Vista', 'city' => 'São Paulo', 'state' => 'sp',
) );
check( 'completo não falta nada', $ok['missing'], array() );
check( 'CEP só com dígitos', $ok['address']['zip_code'], '01310100' );
check( 'UF em maiúsculas', $ok['address']['state'], 'SP' );
check( 'número', $ok['address']['street_number'], '1000' );

$sn = WFMP_Customer::build_address( array( 'zip' => '01310100', 'street' => 'Rua A', 'number' => '', 'neighborhood' => 'Centro', 'city' => 'Recife', 'state' => 'PE' ) );
check( 'sem número vira S/N', $sn['address']['street_number'], 'S/N' );
check( 'S/N não conta como falta', $sn['missing'], array() );

$bad = WFMP_Customer::build_address( array( 'zip' => '123', 'street' => '', 'neighborhood' => '', 'city' => '', 'state' => 'S' ) );
check( 'tudo faltando', $bad['missing'], array( 'CEP', 'endereço', 'bairro', 'cidade', 'estado' ) );
check( 'UF com 3 letras falta', WFMP_Customer::build_address( array( 'zip' => '01310100', 'street' => 'R', 'neighborhood' => 'B', 'city' => 'C', 'state' => 'SPX' ) )['missing'], array( 'estado' ) );
check( 'rua gigante é cortada', strlen( WFMP_Customer::build_address( array( 'street' => str_repeat( 'a', 300 ) ) )['address']['street_name'] ), 100 );

echo "payload do boleto\n";
$payer = array( 'email' => 'a@b.co', 'identification' => array( 'type' => 'CPF', 'number' => '12345678909' ) );
$p     = WFMP_Payload::boleto( 90, 15050, $payer, $ok['address'], 3 );
$pay   = $p['transactions']['payments'][0];
check( 'total', $p['total_amount'], '150.50' );
check( 'soma = total', $pay['amount'], '150.50' );
check( 'referência', $p['external_reference'], '90' );
check( 'meio', $pay['payment_method'], array( 'id' => 'boleto', 'type' => 'ticket' ) );
check( 'vencimento em dias', $pay['expiration_time'], 'P3D' );
check( 'endereço dentro do payer', $p['payer']['address']['zip_code'], '01310100' );
check( 'documento dentro do payer', $p['payer']['identification']['number'], '12345678909' );
check( 'vencimento máximo', WFMP_Payload::boleto( 1, 1000, $payer, $ok['address'], 30 )['transactions']['payments'][0]['expiration_time'], 'P25D' );
check( 'vencimento mínimo', WFMP_Payload::boleto( 1, 1000, $payer, $ok['address'], 0 )['transactions']['payments'][0]['expiration_time'], 'P1D' );
check( 'valor mínimo', WFMP_Payload::BOLETO_MIN_CENTS, 400 );

echo "status\n";
check( 'aguardando é pending', WFMP_Status::state( array( 'status' => 'action_required', 'status_detail' => 'waiting_payment' ) ), 'pending' );
check( 'expirado é cancelado', WFMP_Status::state( array( 'status' => 'expired' ) ), 'cancelled' );
check( 'pago é paid', WFMP_Status::state( array( 'status' => 'processed', 'status_detail' => 'accredited' ) ), 'paid' );

finish();
