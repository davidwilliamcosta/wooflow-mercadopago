<?php
/** php scripts/test-sync.php — sincronização idempotente, trava por pedido e reembolsos. */
require __DIR__ . '/bootstrap-test.php';

$GLOBALS['wfmp_orders']  = array();
$GLOBALS['wfmp_refunds'] = array();
$GLOBALS['wfmp_logs']    = array();
$GLOBALS['wfmp_notices'] = array();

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
	public function get_billing_email(): string { return 'comprador@example.com'; }
	public function get_billing_first_name(): string { return 'Ana'; }
	public function get_billing_last_name(): string { return 'Silva'; }
	public function get_billing_postcode(): string { return '01310-100'; }
	public function get_billing_address_1(): string { return 'Av Paulista'; }
	public function get_billing_city(): string { return 'Sao Paulo'; }
	public function get_billing_state(): string { return 'SP'; }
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
	public static array $scheduled   = array();
	public static function schedule( int $order_id, int $expires_at ): void { self::$scheduled[] = array( $order_id, $expires_at ); }
	public static function unschedule( int $order_id ): void { self::$unscheduled[] = $order_id; }
}

class WC_Payment_Gateway {
	public function get_option( string $key, string $default = '' ): string { return $default; }
	public function get_return_url( WC_Order $order ): string { return 'https://example.com/obrigado/' . $order->get_id(); }
}

function wc_add_notice( string $message, string $type = 'error' ): void {
	$GLOBALS['wfmp_notices'][] = array( $type, $message );
}

function is_email( $email ) {
	return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

require dirname( __DIR__ ) . '/includes/class-api.php';
require dirname( __DIR__ ) . '/includes/class-customer.php';
require dirname( __DIR__ ) . '/includes/class-payload.php';
require dirname( __DIR__ ) . '/includes/class-messages.php';
require dirname( __DIR__ ) . '/includes/class-status.php';
require dirname( __DIR__ ) . '/includes/class-sync.php';
require dirname( __DIR__ ) . '/includes/class-gateway-base.php';
require dirname( __DIR__ ) . '/includes/class-gateway.php';
require dirname( __DIR__ ) . '/includes/class-gateway-pix.php';
require dirname( __DIR__ ) . '/includes/class-gateway-boleto.php';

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

// Volta trava padrão para os testes seguintes.
$wpdb = null;

echo "pagamento aprovado para pedido cancelado\n";
$GLOBALS['wfmp_logs']         = array();
WFMP_Pix_Expiry::$unscheduled = array();
$order_cancelled              = new WC_Order( 201, 'cancelled', 120.50, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD201' ) );
$order_cancelled->save();
$mp_201 = array(
	'id'                 => 'ORD201',
	'external_reference' => '201',
	'status'             => 'processed',
	'status_detail'      => 'accredited',
	'total_paid_amount'  => '120.50',
	'transactions'       => array(
		'payments' => array( array( 'id' => 'PAY201', 'paid_amount' => '120.50' ) ),
	),
);

check( 'pedido cancelado pago devolve paid', WFMP_Sync::apply( $order_cancelled, $mp_201, 'webhook' ), 'paid' );
$after_cancel = $GLOBALS['wfmp_orders'][201];
check( 'pedido cancelado pago vai para on-hold', $after_cancel->get_status(), 'on-hold' );
check( 'payment_complete não foi chamado', $after_cancel->complete_calls, 0 );
check( 'transaction_id gravado', $after_cancel->get_transaction_id(), 'PAY201' );
check( 'meta paid_after_cancel gravada', $after_cancel->get_meta( WFMP_Sync::META_PAID_AFTER_CANCEL ), 'yes' );
check( 'uma única nota de aviso', count( $after_cancel->notes ), 1 );
check(
	'texto exato da nota de aviso',
	$after_cancel->notes[0] ?? '',
	'Mercado Pago: pagamento de R$ 120,50 aprovado para um pedido que estava cancelado. O pedido ficou em espera: confira o estoque e decida entre liberar o pedido ou reembolsar o comprador.'
);
$warn_count = count( array_filter( $GLOBALS['wfmp_logs'], static fn( array $l ): bool => 'warning' === $l[0] ) );
check( 'log de aviso gravado uma vez', $warn_count, 1 );
check( 'expiração desagendada', in_array( 201, WFMP_Pix_Expiry::$unscheduled, true ), true );

// Segunda chamada (webhook/reconciliação repetido) com o mesmo objeto pago.
WFMP_Sync::apply( $order_cancelled, $mp_201, 'reconcile' );
$after_repeat = $GLOBALS['wfmp_orders'][201];
check( 'segunda chamada mantém on-hold', $after_repeat->get_status(), 'on-hold' );
check( 'segunda chamada não chama payment_complete', $after_repeat->complete_calls, 0 );
check( 'segunda chamada não duplica nota', count( $after_repeat->notes ), 1 );
$warn_count_2 = count( array_filter( $GLOBALS['wfmp_logs'], static fn( array $l ): bool => 'warning' === $l[0] ) );
check( 'segunda chamada não duplica log warning', $warn_count_2, 1 );

echo "pedido on-hold comum continua indo para processing\n";
$order_normal = new WC_Order( 202, 'on-hold', 80.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD202' ) );
$order_normal->save();
$mp_202 = array(
	'id'                 => 'ORD202',
	'external_reference' => '202',
	'status'             => 'processed',
	'status_detail'      => 'accredited',
	'total_paid_amount'  => '80.00',
	'transactions'       => array(
		'payments' => array( array( 'id' => 'PAY202', 'paid_amount' => '80.00' ) ),
	),
);
WFMP_Sync::apply( $order_normal, $mp_202, 'webhook' );
check( 'on-hold comum vai para processing', $GLOBALS['wfmp_orders'][202]->get_status(), 'processing' );
check( 'on-hold comum chama payment_complete', $GLOBALS['wfmp_orders'][202]->complete_calls, 1 );
check( 'on-hold comum não grava meta paid_after_cancel', $GLOBALS['wfmp_orders'][202]->get_meta( WFMP_Sync::META_PAID_AFTER_CANCEL ), '' );

echo "gancho de cancelamento no WooCommerce\n";
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings'] = array( 'access_token' => 'TEST-token-ok' );
$api_calls = array();
$mock_get  = array();
WFMP_API::$transport = static function ( string $method, string $url, array $args ) use ( &$api_calls, &$mock_get ): array {
	$api_calls[] = array( $method, $url, $args['headers']['X-Idempotency-Key'] ?? '' );
	if ( 'GET' === $method ) {
		return $mock_get;
	}
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( array( 'id' => 'ORD301', 'status' => 'canceled', 'status_detail' => 'canceled' ) ),
	);
};

// 1. Orders pendente -> chama cancel_order.
$api_calls                    = array();
WFMP_Pix_Expiry::$unscheduled = array();
$mock_get                     = array(
	'response' => array( 'code' => 200 ),
	'body'     => json_encode( array( 'id' => 'ORD301', 'status' => 'action_required', 'status_detail' => 'waiting_payment' ) ),
);
$order_301 = new WC_Order( 301, 'cancelled', 50.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD301' ) );
$order_301->save();
WFMP_Sync::on_order_cancelled( 301, $order_301 );
check( 'pendente faz GET e POST /cancel', count( $api_calls ), 2 );
check( 'POST /cancel na URL certa', $api_calls[1][0] . ' ' . $api_calls[1][1], 'POST https://api.mercadopago.com/v1/orders/ORD301/cancel' );
check( 'chave de idempotência do cancel', $api_calls[1][2], 'mp.301.cancel.1' );
check( 'nota de cobrança cancelada gravada', end( $GLOBALS['wfmp_orders'][301]->notes ), 'Mercado Pago: cobrança pendente cancelada.' );
check( 'expiração desagendada após cancelamento', in_array( 301, WFMP_Pix_Expiry::$unscheduled, true ), true );

// 2. Orders já paga -> NÃO chama cancel_order.
$api_calls                    = array();
WFMP_Pix_Expiry::$unscheduled = array();
$mock_get                     = array(
	'response' => array( 'code' => 200 ),
	'body'     => json_encode( array( 'id' => 'ORD302', 'status' => 'processed', 'status_detail' => 'accredited' ) ),
);
$order_302 = new WC_Order( 302, 'cancelled', 50.00, 'dw_mercadopago', array( WFMP_Sync::META_ORDER_ID => 'ORD302' ) );
$order_302->save();
WFMP_Sync::on_order_cancelled( 302, $order_302 );
check( 'pedido pago faz só GET e não cancela', count( $api_calls ), 1 );
check( 'expiração desagendada mesmo sem cancelar', in_array( 302, WFMP_Pix_Expiry::$unscheduled, true ), true );

// 3. Orders já cancelada -> NÃO chama cancel_order.
$api_calls = array();
$mock_get  = array(
	'response' => array( 'code' => 200 ),
	'body'     => json_encode( array( 'id' => 'ORD303', 'status' => 'canceled', 'status_detail' => 'canceled' ) ),
);
$order_303 = new WC_Order( 303, 'cancelled', 50.00, 'dw_mercadopago_boleto', array( WFMP_Sync::META_ORDER_ID => 'ORD303' ) );
$order_303->save();
WFMP_Sync::on_order_cancelled( 303, $order_303 );
check( 'pedido já cancelado na Orders não chama cancel_order', count( $api_calls ), 1 );

// 4. Pedido de outro gateway -> não chama API.
$api_calls = array();
$order_304 = new WC_Order( 304, 'cancelled', 50.00, 'bacs', array( WFMP_Sync::META_ORDER_ID => 'ORD304' ) );
WFMP_Sync::on_order_cancelled( 304, $order_304 );
check( 'pedido de outro gateway ignorado', count( $api_calls ), 0 );

// 5. Falha na API não bloqueia cancelamento, grava nota e desagenda expiração.
$api_calls                    = array();
WFMP_Pix_Expiry::$unscheduled = array();
$mock_get                     = array(
	'response' => array( 'code' => 500 ),
	'body'     => json_encode( array( 'message' => 'erro interno' ) ),
);
$order_305 = new WC_Order( 305, 'cancelled', 50.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD305' ) );
$order_305->save();
$threw = false;
try {
	WFMP_Sync::on_order_cancelled( 305, $order_305 );
} catch ( \Throwable $e ) {
	$threw = true;
}
check( 'falha da API não lança exceção', $threw, false );
check( 'falha da API grava nota curta', end( $order_305->notes ), 'Mercado Pago: não foi possível cancelar a cobrança pendente automaticamente.' );
check( 'falha da API ainda desagenda expiração', in_array( 305, WFMP_Pix_Expiry::$unscheduled, true ), true );

WFMP_API::$transport = null;

echo "posse e adoção da cobrança (belongs_to / apply)\n";
$mp_pix_123 = array(
	'id'                 => 'ORD123_PIX',
	'external_reference' => '123',
	'status'             => 'processed',
	'status_detail'      => 'accredited',
	'total_amount'       => '150.00',
	'total_paid_amount'  => '150.00',
	'transactions'       => array(
		'payments' => array(
			array(
				'id'             => 'PAY123_PIX',
				'paid_amount'    => '150.00',
				'payment_method' => array( 'id' => 'pix', 'type' => 'bank_transfer' ),
			),
		),
	),
);

$order_123 = new WC_Order( 123, 'pending', 150.00, 'dw_mercadopago_pix' );
$order_123->save();

// Referências inválidas (123-x, WC-123, vazia sem id guardado) não atualizam o pedido 123.
$GLOBALS['wfmp_logs'] = array();
$mp_ref_suffix        = array_merge( $mp_pix_123, array( 'external_reference' => '123-x' ) );
check( 'belongs_to recusa 123-x', WFMP_Sync::belongs_to( $order_123, $mp_ref_suffix ), false );
check( 'apply ignora 123-x', WFMP_Sync::apply( $order_123, $mp_ref_suffix, 'webhook' ), 'skipped' );
check( 'pedido 123 continua pending após 123-x', $GLOBALS['wfmp_orders'][123]->get_status(), 'pending' );
check( 'META_ORDER_ID não gravado após 123-x', $GLOBALS['wfmp_orders'][123]->get_meta( WFMP_Sync::META_ORDER_ID ), '' );
check( 'nenhuma nota gravada na recusa 123-x', count( $GLOBALS['wfmp_orders'][123]->notes ), 0 );
$last_log = end( $GLOBALS['wfmp_logs'] );
check( 'log warning na recusa de referência', $last_log[0] ?? '', 'warning' );
check( 'log traz pedido, id e motivo referência', str_contains( $last_log[1] ?? '', '123' ) && str_contains( $last_log[1] ?? '', 'ORD123_PIX' ) && str_contains( $last_log[1] ?? '', 'referência' ), true );

$mp_ref_prefix = array_merge( $mp_pix_123, array( 'external_reference' => 'WC-123' ) );
check( 'belongs_to recusa WC-123', WFMP_Sync::belongs_to( $order_123, $mp_ref_prefix ), false );
check( 'apply ignora WC-123', WFMP_Sync::apply( $order_123, $mp_ref_prefix, 'webhook' ), 'skipped' );

$mp_ref_empty = array_merge( $mp_pix_123, array( 'external_reference' => '' ) );
check( 'belongs_to recusa referência vazia sem id guardado', WFMP_Sync::belongs_to( $order_123, $mp_ref_empty ), false );
check( 'apply ignora referência vazia sem id guardado', WFMP_Sync::apply( $order_123, $mp_ref_empty, 'webhook' ), 'skipped' );

// Adoção com valor diferente ou ausente.
$GLOBALS['wfmp_logs'] = array();
$mp_wrong_amount      = array_merge( $mp_pix_123, array( 'total_amount' => '149.99' ) );
check( 'belongs_to recusa valor diferente', WFMP_Sync::belongs_to( $order_123, $mp_wrong_amount ), false );
check( 'apply ignora valor diferente na adoção', WFMP_Sync::apply( $order_123, $mp_wrong_amount, 'webhook' ), 'skipped' );
check( 'log traz motivo valor', str_contains( end( $GLOBALS['wfmp_logs'] )[1] ?? '', 'valor' ), true );
check( 'nenhuma nota gravada na recusa de valor', count( $GLOBALS['wfmp_orders'][123]->notes ), 0 );

$mp_missing_amount = $mp_pix_123;
unset( $mp_missing_amount['total_amount'] );
check( 'belongs_to recusa sem total_amount na adoção', WFMP_Sync::belongs_to( $order_123, $mp_missing_amount ), false );

// Adoção com meio diferente.
$GLOBALS['wfmp_logs'] = array();
$mp_wrong_method      = $mp_pix_123;
$mp_wrong_method['transactions']['payments'][0]['payment_method'] = array( 'id' => 'visa', 'type' => 'credit_card' );
check( 'belongs_to recusa cartão em pedido Pix', WFMP_Sync::belongs_to( $order_123, $mp_wrong_method ), false );
check( 'apply ignora meio diferente na adoção', WFMP_Sync::apply( $order_123, $mp_wrong_method, 'webhook' ), 'skipped' );
check( 'log traz motivo meio', str_contains( end( $GLOBALS['wfmp_logs'] )[1] ?? '', 'meio' ), true );
check( 'nenhuma nota gravada na recusa de meio', count( $GLOBALS['wfmp_orders'][123]->notes ), 0 );

// Adoção correta para Pix, cartão (crédito/débito) e boleto.
check( 'belongs_to aceita adoção Pix correta', WFMP_Sync::belongs_to( $order_123, $mp_pix_123 ), true );
check( 'apply adota e confirma pedido Pix', WFMP_Sync::apply( $order_123, $mp_pix_123, 'webhook' ), 'paid' );
check( 'META_ORDER_ID gravado na adoção', $GLOBALS['wfmp_orders'][123]->get_meta( WFMP_Sync::META_ORDER_ID ), 'ORD123_PIX' );
check( 'pedido 123 marcado como processing na adoção', $GLOBALS['wfmp_orders'][123]->get_status(), 'processing' );

$order_124_card = new WC_Order( 124, 'pending', 200.00, 'dw_mercadopago' );
$mp_card_credit = array(
	'id' => 'ORD124_C', 'external_reference' => '124', 'total_amount' => '200.00',
	'transactions' => array( 'payments' => array( array( 'payment_method' => array( 'id' => 'visa', 'type' => 'credit_card' ) ) ) ),
);
$mp_card_debit = array(
	'id' => 'ORD124_D', 'external_reference' => '124', 'total_amount' => '200.00',
	'transactions' => array( 'payments' => array( array( 'payment_method' => array( 'id' => 'debvisa', 'type' => 'debit_card' ) ) ) ),
);
check( 'belongs_to aceita credit_card em dw_mercadopago', WFMP_Sync::belongs_to( $order_124_card, $mp_card_credit ), true );
check( 'belongs_to aceita debit_card em dw_mercadopago', WFMP_Sync::belongs_to( $order_124_card, $mp_card_debit ), true );
check( 'belongs_to recusa pix em dw_mercadopago', WFMP_Sync::belongs_to( $order_124_card, array_merge( $mp_pix_123, array( 'external_reference' => '124', 'total_amount' => '200.00' ) ) ), false );

$order_125_boleto = new WC_Order( 125, 'pending', 75.00, 'dw_mercadopago_boleto' );
$mp_boleto_125    = array(
	'id' => 'ORD125_B', 'external_reference' => '125', 'total_amount' => '75.00',
	'transactions' => array( 'payments' => array( array( 'payment_method' => array( 'id' => 'boleto', 'type' => 'ticket' ) ) ) ),
);
check( 'belongs_to aceita boleto em dw_mercadopago_boleto', WFMP_Sync::belongs_to( $order_125_boleto, $mp_boleto_125 ), true );
check( 'belongs_to recusa pix em dw_mercadopago_boleto', WFMP_Sync::belongs_to( $order_125_boleto, array_merge( $mp_pix_123, array( 'external_reference' => '125', 'total_amount' => '75.00' ) ) ), false );

// Pedido com id guardado segue como hoje (inclusive com referência vazia quando o id bate).
$order_126 = new WC_Order( 126, 'on-hold', 90.00, 'dw_mercadopago_pix', array( WFMP_Sync::META_ORDER_ID => 'ORD126' ) );
$order_126->save();
$mp_126_empty_ref = array(
	'id' => 'ORD126', 'external_reference' => '', 'status' => 'processed', 'status_detail' => 'accredited', 'total_paid_amount' => '90.00',
	'transactions' => array( 'payments' => array( array( 'id' => 'PAY126', 'paid_amount' => '90.00' ) ) ),
);
check( 'belongs_to aceita referência vazia quando id guardado bate', WFMP_Sync::belongs_to( $order_126, $mp_126_empty_ref ), true );
check( 'belongs_to recusa referência vazia quando id difere do guardado', WFMP_Sync::belongs_to( $order_126, array_merge( $mp_126_empty_ref, array( 'id' => 'ORD999' ) ) ), false );
check( 'belongs_to recusa 126-x mesmo com id guardado igual', WFMP_Sync::belongs_to( $order_126, array_merge( $mp_126_empty_ref, array( 'external_reference' => '126-x' ) ) ), false );
check( 'apply confirma pedido com id guardado e referência vazia', WFMP_Sync::apply( $order_126, $mp_126_empty_ref, 'webhook' ), 'paid' );
check( 'pedido 126 foi para processing', $GLOBALS['wfmp_orders'][126]->get_status(), 'processing' );

echo "limpeza de restos da tentativa anterior (forget_attempt, adopt e resume_existing)\n";
$full_attempt_meta = array(
	WFMP_Sync::META_ORDER_ID          => 'ORD_ANTIGA',
	WFMP_Sync::META_PAYMENT_ID        => 'PAY_ANTIGA',
	WFMP_Sync::META_STATUS            => 'failed/rejected',
	WFMP_Sync::META_PAID_AFTER_CANCEL => 'yes',
	'_mercadopago_3ds_url'            => 'https://acs.example/old',
	'_mercadopago_pix_qr_code'        => 'QR_ANTIGO',
	'_mercadopago_pix_qr_base64'      => 'BASE64_ANTIGO',
	'_mercadopago_pix_ticket_url'     => 'https://mp.example/pix-antigo',
	WFMP_Sync::META_PIX_EXPIRES       => '1700000000',
	WFMP_Sync::META_BOLETO_URL        => 'https://mp.example/boleto-antigo',
	WFMP_Sync::META_BOLETO_LINE       => '11111.22222',
	WFMP_Sync::META_BOLETO_DUE        => '1700000100',
	'_mercadopago_underpaid'          => 'yes',
	WFMP_Sync::META_REFUNDED          => '2500',
	WFMP_Sync::META_CHARGEBACK        => 'yes',
);

// 1. Pedido com metas de Pix antigas que adota nova cobrança Pix fica com o QR novo e preserva histórico.
WFMP_Pix_Expiry::$unscheduled = array();
$order_pix_retry              = new WC_Order( 401, 'failed', 100.00, 'dw_mercadopago_pix', $full_attempt_meta );
$order_pix_retry->save();
$mp_pix_new = array(
	'id'                 => 'ORD_NOVA',
	'external_reference' => '401',
	'status'             => 'action_required',
	'status_detail'      => 'waiting_transfer',
	'total_amount'       => '100.00',
	'transactions'       => array(
		'payments' => array(
			array(
				'id'                 => 'PAY_NOVA',
				'date_of_expiration' => '2030-01-10T12:00:00-03:00',
				'payment_method'     => array(
					'id'             => 'pix',
					'type'           => 'bank_transfer',
					'qr_code'        => 'QR_NOVO',
					'qr_code_base64' => 'BASE64_NOVO',
					'ticket_url'     => 'https://mp.example/pix-novo',
				),
			),
		),
	),
);
WFMP_Sync::adopt( $order_pix_retry, $mp_pix_new );
$after_adopt_keys = array_keys( $order_pix_retry->meta );
sort( $after_adopt_keys );
check( 'adopt mantém só META_REFUNDED e META_CHARGEBACK', $after_adopt_keys, array( WFMP_Sync::META_CHARGEBACK, WFMP_Sync::META_REFUNDED ) );
check( 'adopt desagenda expiração anterior', in_array( 401, WFMP_Pix_Expiry::$unscheduled, true ), true );

$order_pix_retry->save();
check( 'apply na nova tentativa Pix devolve pending', WFMP_Sync::apply( $order_pix_retry, $mp_pix_new, 'checkout' ), 'pending' );
$persisted_401 = $GLOBALS['wfmp_orders'][401];
check( 'QR novo gravado após adopt', $persisted_401->get_meta( '_mercadopago_pix_qr_code' ), 'QR_NOVO' );
check( 'base64 novo gravado após adopt', $persisted_401->get_meta( '_mercadopago_pix_qr_base64' ), 'BASE64_NOVO' );
check( 'ticket_url novo gravado após adopt', $persisted_401->get_meta( '_mercadopago_pix_ticket_url' ), 'https://mp.example/pix-novo' );
check( 'prazo Pix novo gravado após adopt', $persisted_401->get_meta( WFMP_Sync::META_PIX_EXPIRES ), (string) strtotime( '2030-01-10T12:00:00-03:00' ) );
check( 'META_ORDER_ID atualizado para ORD_NOVA', $persisted_401->get_meta( WFMP_Sync::META_ORDER_ID ), 'ORD_NOVA' );
check( 'META_REFUNDED preservado após adopt + apply', $persisted_401->get_meta( WFMP_Sync::META_REFUNDED ), '2500' );
check( 'META_CHARGEBACK preservado após adopt + apply', $persisted_401->get_meta( WFMP_Sync::META_CHARGEBACK ), 'yes' );

// 2. resume_existing e adopt apagam exatamente a mesma lista e preservam META_REFUNDED / META_CHARGEBACK.
$GLOBALS['wfmp_options']['woocommerce_dw_mercadopago_settings'] = array( 'access_token' => 'TEST-token-ok' );
WFMP_API::$transport = static function (): array {
	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( array( 'id' => 'ORD_ANTIGA', 'status' => 'failed', 'status_detail' => 'rejected_by_issuer' ) ),
	);
};
WFMP_Pix_Expiry::$unscheduled = array();
$order_resume                 = new WC_Order( 402, 'failed', 100.00, 'dw_mercadopago', $full_attempt_meta );
$order_resume->save();

$gateway_card    = ( new ReflectionClass( WFMP_Gateway::class ) )->newInstanceWithoutConstructor();
$resume_method   = new ReflectionMethod( WFMP_Gateway::class, 'resume_existing' );
$resume_result   = $resume_method->invoke( $gateway_card, $order_resume );
$after_res_keys  = array_keys( $order_resume->meta );
sort( $after_res_keys );
check( 'resume_existing devolve null em cobrança recusada', $resume_result, null );
check( 'resume_existing e adopt apagam a mesma lista', $after_res_keys, $after_adopt_keys );
check( 'resume_existing preserva META_REFUNDED', $order_resume->get_meta( WFMP_Sync::META_REFUNDED ), '2500' );
check( 'resume_existing desagenda expiração anterior', in_array( 402, WFMP_Pix_Expiry::$unscheduled, true ), true );

// 3. Pix e boleto sobem _mercadopago_attempt em resposta 2xx com falha ou sem QR/link.
$pix_gateway    = ( new ReflectionClass( WFMP_Gateway_Pix::class ) )->newInstanceWithoutConstructor();
$boleto_gateway = ( new ReflectionClass( WFMP_Gateway_Boleto::class ) )->newInstanceWithoutConstructor();

// 3a. Pix 2xx mas apply devolve failed.
$order_pix_fail = new WC_Order( 403, 'pending', 50.00, 'dw_mercadopago_pix' );
$order_pix_fail->save();
WFMP_API::$transport = static function (): array {
	return array(
		'response' => array( 'code' => 201 ),
		'body'     => json_encode(
			array(
				'id'                 => 'ORD403',
				'external_reference' => '403',
				'status'             => 'failed',
				'status_detail'      => 'rejected_other',
				'total_amount'       => '50.00',
				'transactions'       => array(
					'payments' => array(
						array( 'id' => 'PAY403', 'payment_method' => array( 'id' => 'pix', 'type' => 'bank_transfer', 'qr_code' => 'QR_FAILED' ) ),
					),
				),
			)
		),
	);
};
$res_pix_fail = $pix_gateway->process_payment( 403 );
check( 'Pix 2xx failed devolve fail', $res_pix_fail['result'] ?? '', 'fail' );
check( 'Pix 2xx failed sobe _mercadopago_attempt para 2', $GLOBALS['wfmp_orders'][403]->get_meta( '_mercadopago_attempt' ), '2' );

// 3b. Pix 2xx pending mas sem QR Code.
$order_pix_noqr = new WC_Order( 404, 'pending', 50.00, 'dw_mercadopago_pix' );
$order_pix_noqr->save();
WFMP_API::$transport = static function (): array {
	return array(
		'response' => array( 'code' => 201 ),
		'body'     => json_encode(
			array(
				'id'                 => 'ORD404',
				'external_reference' => '404',
				'status'             => 'action_required',
				'status_detail'      => 'waiting_transfer',
				'total_amount'       => '50.00',
				'transactions'       => array(
					'payments' => array(
						array( 'id' => 'PAY404', 'payment_method' => array( 'id' => 'pix', 'type' => 'bank_transfer' ) ),
					),
				),
			)
		),
	);
};
$res_pix_noqr = $pix_gateway->process_payment( 404 );
check( 'Pix 2xx sem QR devolve fail', $res_pix_noqr['result'] ?? '', 'fail' );
check( 'Pix 2xx sem QR sobe _mercadopago_attempt para 2', $GLOBALS['wfmp_orders'][404]->get_meta( '_mercadopago_attempt' ), '2' );

// 3c. Boleto 2xx mas apply devolve cancelled.
$boleto_meta       = array( '_billing_cpf' => '52998224725', '_billing_number' => '100', '_billing_neighborhood' => 'Centro' );
$order_boleto_fail = new WC_Order( 405, 'pending', 50.00, 'dw_mercadopago_boleto', $boleto_meta );
$order_boleto_fail->save();
WFMP_API::$transport = static function (): array {
	return array(
		'response' => array( 'code' => 201 ),
		'body'     => json_encode(
			array(
				'id'                 => 'ORD405',
				'external_reference' => '405',
				'status'             => 'canceled',
				'status_detail'      => 'canceled',
				'total_amount'       => '50.00',
				'transactions'       => array(
					'payments' => array(
						array( 'id' => 'PAY405', 'payment_method' => array( 'id' => 'boleto', 'type' => 'ticket', 'ticket_url' => 'https://mp.example/b405' ) ),
					),
				),
			)
		),
	);
};
$res_boleto_fail = $boleto_gateway->process_payment( 405 );
check( 'Boleto 2xx cancelled devolve fail', $res_boleto_fail['result'] ?? '', 'fail' );
check( 'Boleto 2xx cancelled sobe _mercadopago_attempt para 2', $GLOBALS['wfmp_orders'][405]->get_meta( '_mercadopago_attempt' ), '2' );

// 3d. Boleto 2xx pending mas sem ticket_url.
$order_boleto_nourl = new WC_Order( 406, 'pending', 50.00, 'dw_mercadopago_boleto', $boleto_meta );
$order_boleto_nourl->save();
WFMP_API::$transport = static function (): array {
	return array(
		'response' => array( 'code' => 201 ),
		'body'     => json_encode(
			array(
				'id'                 => 'ORD406',
				'external_reference' => '406',
				'status'             => 'action_required',
				'status_detail'      => 'waiting_payment',
				'total_amount'       => '50.00',
				'transactions'       => array(
					'payments' => array(
						array( 'id' => 'PAY406', 'payment_method' => array( 'id' => 'boleto', 'type' => 'ticket' ) ),
					),
				),
			)
		),
	);
};
$res_boleto_nourl = $boleto_gateway->process_payment( 406 );
check( 'Boleto 2xx sem link devolve fail', $res_boleto_nourl['result'] ?? '', 'fail' );
check( 'Boleto 2xx sem link sobe _mercadopago_attempt para 2', $GLOBALS['wfmp_orders'][406]->get_meta( '_mercadopago_attempt' ), '2' );

WFMP_API::$transport = null;

finish();
