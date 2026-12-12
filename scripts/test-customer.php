<?php
/** php scripts/test-customer.php — CPF, CNPJ numérico e CNPJ alfanumérico. */
require __DIR__ . '/bootstrap-test.php';

class WC_Order {
	/** @param array<string,string> $meta */
	public function __construct(
		private array $meta = array(),
		private string $email = 'comprador@example.com',
		private string $first = 'Ana',
		private string $last = 'Silva'
	) {}
	public function get_billing_email(): string { return $this->email; }
	public function get_billing_first_name(): string { return $this->first; }
	public function get_billing_last_name(): string { return $this->last; }
	public function get_meta( string $key ): string { return $this->meta[ $key ] ?? ''; }
}

require dirname( __DIR__ ) . '/includes/class-customer.php';

echo "normalização e validação de CPF/CNPJ\n";
check( 'CNPJ alfanumérico oficial válido', WFMP_Customer::is_valid_tax_id( '12ABC34501DE35' ), true );
check( 'CNPJ alfanumérico com DV errado inválido', WFMP_Customer::is_valid_tax_id( '12ABC34501DE36' ), false );
check( 'CNPJ alfanumérico com letra no DV inválido', WFMP_Customer::is_valid_tax_id( '12ABC34501DE3A' ), false );
check( 'CNPJ numérico antigo válido (11222333000181)', WFMP_Customer::is_valid_tax_id( '11222333000181' ), true );
check( 'CNPJ numérico antigo válido (12345678000195)', WFMP_Customer::is_valid_tax_id( '12345678000195' ), true );
check( 'CNPJ numérico com DV errado inválido', WFMP_Customer::is_valid_tax_id( '11222333000182' ), false );
check( 'CNPJ repetido inválido', WFMP_Customer::is_valid_tax_id( '00000000000000' ), false );
check( 'CPF válido', WFMP_Customer::is_valid_tax_id( '12345678909' ), true );
check( 'CPF com letras inválido', WFMP_Customer::is_valid_tax_id( '1234567890A' ), false );
check( 'CPF repetido inválido', WFMP_Customer::is_valid_tax_id( '11111111111' ), false );
check( 'tamanho errado inválido', WFMP_Customer::is_valid_tax_id( '12ABC345' ), false );

echo "normalização mascarada e minúsculas\n";
check( 'mascarado e minúsculo', WFMP_Customer::normalize_tax_id( '12.abc.345/01de-35' ), '12ABC34501DE35' );

$order_alpha = new WC_Order( array( '_billing_cnpj' => ' 12.abc.345/01de-35 ' ) );
check( 'tax_id_from_order alfanumérico', WFMP_Customer::tax_id_from_order( $order_alpha ), '12ABC34501DE35' );
$payer_alpha = WFMP_Customer::payer_from_order( $order_alpha );
check( 'payer_from_order tipo CNPJ', $payer_alpha['identification']['type'] ?? null, 'CNPJ' );
check( 'payer_from_order número normalizado', $payer_alpha['identification']['number'] ?? null, '12ABC34501DE35' );

$order_bad = new WC_Order( array( '_billing_cnpj' => '12.abc.345/01de-99' ) );
$payer_bad = WFMP_Customer::payer_from_order( $order_bad );
check( 'payer sem identification quando DV errado', array_key_exists( 'identification', $payer_bad ), false );

$order_cpf = new WC_Order( array( '_billing_cpf' => '123.456.789-09' ) );
$payer_cpf = WFMP_Customer::payer_from_order( $order_cpf );
check( 'payer CPF continua CPF', $payer_cpf['identification'] ?? null, array( 'type' => 'CPF', 'number' => '12345678909' ) );

finish();
