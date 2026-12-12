<?php
/** php scripts/test-sync.php — sincronização idempotente, trava por pedido e reembolsos. */
require __DIR__ . '/bootstrap-test.php';

$GLOBALS['wfmp_orders']  = array();
$GLOBALS['wfmp_refunds'] = array();
$GLOBALS['wfmp_logs']    = array();

class WC_Order {
	public array $notes          = array();
	public int $complete_calls   = 0;
	public int $save_calls       = 0;
	public string $transaction   = '';
	/** @var array<string,mixed> */
	public array $meta           = array();

	public function __construct(
		private int $id,
		private string $status = 'on-hold',
		private float $total = 100.00,
		private string $method = 'dw_mercadopago_pix',
		array $meta = array()
	) {
		$this->meta = $meta;
	}

	public function get_id(): int { return $this->id; }
	public function get_status(): string { return $this->status; }
	public function get_total(): float { return $this->total; }
	public function get_payment_method(): string { return $this->method; }
	public function is_paid(): bool { return in_array( $this->status, array( 'processing', 'completed' ), true ); }

	/** @param string|array<int,string> $status */
	public function has_status( $status ): bool {
		return is_array( $status ) ? in_array( $this->status, $status, true ) : $this->status === $status;
	}

	public function get_meta( string $key ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( string $key, $value ): void { $this->meta[ $key ] = $value; }
	public function delete_meta_data( string $key ): void { unset( $this->meta[ $key ] ); }

	public function set_transaction_id( string $id ): void { $this->transaction = $id; }
	public function get_transaction_id(): string { return $this->transaction; }

	public function payment_complete( string $tx = '' ): void {
		++$this->complete_calls;
		if ( '' !== $tx ) {
			$this->transaction = $tx;
		}
		$this->status = 'processing';
		$this->save();
	}

	public function update_status( string $new_status, string $note = '' ): void {
		$this->status = $new_status;
		if ( '' !== $note ) {
			$this->add_order_note( $note );
		}
		$this->save();
	}

	public function add_order_note( string $note ): void { $this->notes[] = $note; }

	public function save(): void {
		++$this->save_calls;
		$GLOBALS['wfmp_orders'][ $this->id ] = clone $this;
	}
}

function wc_get_order( int $id ): ?WC_Order {
	return isset( $GLOBALS['wfmp_orders'][ $id ] ) ? clone $GLOBALS['wfmp_orders'][ $id ] : null;
}

function wc_price( float $amount ): string {
	return 'R$ ' . number_format( $amount, 2, ',', '.' );
}

function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }

function add_option( string $name, $value, string $deprecated = '', $autoload = 'yes' ): bool {
	if ( array_key_exists( $name, $GLOBALS['wfmp_options'] ) ) {
		return false;
	}
	$GLOBALS['wfmp_options'][ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	unset( $GLOBALS['wfmp_options'][ $name ] );
	return true;
}

function wc_create_refund( array $args ) {
	$GLOBALS['wfmp_refunds'][] = $args;
	return (object) array( 'id' => count( $GLOBALS['wfmp_refunds'] ) );
}

class WFMP_Logger {
	public static function log( string $message, string $level = 'info' ): void {
		$GLOBALS['wfmp_logs'][] = array( $level, $message );
	}
}

class WFMP_Pix_Expiry {
	public static array $unscheduled = array();
	public static function unschedule( int $order_id ): void { self::$unscheduled[] = $order_id; }
}

require dirname( __DIR__ ) . '/includes/class-api.php';
require dirname( __DIR__ ) . '/includes/class-status.php';
require dirname( __DIR__ ) . '/includes/class-sync.php';

echo "idempotência de pagamento com objeto desatualizado (recarrega sob trava)\n";
$order = new WC_Order( 101, 'on-hold', 100.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD101' ) );
$order->save();
$stale_copy = clone $order;

$mp_paid = array(
	'id'                 => 'ORD101',
	'external_reference' => '101',
	'status'             => 'processed',
	'status_detail'      => 'accredited',
	'total_paid_amount'  => '100.00',
	'transactions'       => array(
		'payments' => array( array( 'id' => 'PAY101', 'paid_amount' => '100.00' ) ),
	),
);

check( 'primeira aplicação paga', WFMP_Sync::apply( $order, $mp_paid, 'webhook' ), 'paid' );
check( 'segunda aplicação com cópia antiga não repete', WFMP_Sync::apply( $stale_copy, $mp_paid, 'polling' ), 'paid' );
$persisted = $GLOBALS['wfmp_orders'][101];
check( 'payment_complete chamado uma única vez', $persisted->complete_calls, 1 );
check( 'uma única nota de confirmação', count( $persisted->notes ), 1 );
check( 'status processing', $persisted->get_status(), 'processing' );

echo "idempotência de reembolso\n";
$mp_refunded = array(
	'id'                 => 'ORD101',
	'external_reference' => '101',
	'status'             => 'processed',
	'status_detail'      => 'partially_refunded',
	'total_paid_amount'  => '100.00',
	'transactions'       => array(
		'payments' => array( array( 'id' => 'PAY101', 'paid_amount' => '100.00' ) ),
		'refunds'  => array( array( 'id' => 'REF101', 'amount' => '30.00', 'status' => 'processed' ) ),
	),
);
$stale_paid = clone $GLOBALS['wfmp_orders'][101];
WFMP_Sync::apply( $stale_paid, $mp_refunded, 'webhook' );
WFMP_Sync::apply( $stale_paid, $mp_refunded, 'reconcile' );
check( 'um único wc_create_refund criado', count( $GLOBALS['wfmp_refunds'] ), 1 );
check( 'valor reembolsado correto', (float) ( $GLOBALS['wfmp_refunds'][0]['amount'] ?? 0 ), 30.0 );
check( 'meta refunded salva', $GLOBALS['wfmp_orders'][101]->get_meta( WFMP_Sync::META_REFUNDED ), '3000' );
check( 'nota de reembolso inclui id REF101', end( $GLOBALS['wfmp_orders'][101]->notes ), 'Mercado Pago: reembolso REF101 de R$ 30,00 confirmado.' );

$mp_refund_noid = array(
	'id'                 => 'ORD101',
	'external_reference' => '101',
	'status'             => 'refunded',
	'status_detail'      => 'refunded',
	'total_paid_amount'  => '100.00',
	'transactions'       => array(
		'payments' => array( array( 'id' => 'PAY101', 'paid_amount' => '100.00', 'refunded_amount' => '100.00' ) ),
	),
);
WFMP_Sync::apply( clone $GLOBALS['wfmp_orders'][101], $mp_refund_noid, 'webhook' );
check( 'nota de reembolso sem id mantém texto padrão', end( $GLOBALS['wfmp_orders'][101]->notes ), 'Mercado Pago: reembolso de R$ 70,00 feito.' );

echo "trava via GET_LOCK e fallback add_option\n";
$wpdb = new class() {
	public array $queries = array();
	public $next_lock     = '1';
	public function prepare( string $sql, ...$args ): string { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $sql ), $args ); }
	public function get_var( string $sql ) {
		$this->queries[] = $sql;
		if ( str_contains( $sql, 'GET_LOCK' ) ) {
			return $this->next_lock;
		}
		return '1';
	}
};

$order_lock = new WC_Order( 102, 'on-hold', 50.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD102' ) );
$order_lock->save();
$mp_102 = array(
	'id' => 'ORD102', 'external_reference' => '102', 'status' => 'processed', 'status_detail' => 'accredited', 'total_paid_amount' => '50.00',
	'transactions' => array( 'payments' => array( array( 'id' => 'PAY102', 'paid_amount' => '50.00' ) ) ),
);

$wpdb->next_lock = '0';
check( 'trava ocupada devolve locked', WFMP_Sync::apply( $order_lock, $mp_102, 'webhook' ), 'locked' );
check( 'pedido não muda quando travado', $GLOBALS['wfmp_orders'][102]->get_status(), 'on-hold' );

$wpdb->next_lock = '1';
$wpdb->queries   = array();
check( 'GET_LOCK livre aplica', WFMP_Sync::apply( $order_lock, $mp_102, 'webhook' ), 'paid' );
check( 'RELEASE_LOCK chamado no finally', str_contains( end( $wpdb->queries ), 'RELEASE_LOCK' ), true );

$wpdb->next_lock = null;
$order_opt = new WC_Order( 103, 'on-hold', 50.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD103' ) );
$order_opt->save();
$mp_103 = array(
	'id' => 'ORD103', 'external_reference' => '103', 'status' => 'processed', 'status_detail' => 'accredited', 'total_paid_amount' => '50.00',
	'transactions' => array( 'payments' => array( array( 'id' => 'PAY103', 'paid_amount' => '50.00' ) ) ),
);
$GLOBALS['wfmp_options']['_wfmp_lock_103'] = ( time() - 60 ) . ':stale';
check( 'fallback add_option limpa trava expirada e aplica', WFMP_Sync::apply( $order_opt, $mp_103, 'webhook' ), 'paid' );
check( 'option da trava removida no finally', array_key_exists( '_wfmp_lock_103', $GLOBALS['wfmp_options'] ), false );

$GLOBALS['wfmp_options']['_wfmp_lock_103'] = ( time() + 60 ) . ':active';
check( 'trava add_option ativa devolve null com timeout 0', WFMP_Sync::acquire_lock( 103, 0 ), null );
unset( $GLOBALS['wfmp_options']['_wfmp_lock_103'] );

finish();
