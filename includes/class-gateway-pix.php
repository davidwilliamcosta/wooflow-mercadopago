<?php
defined( 'ABSPATH' ) || exit;

/** Pix. Credenciais e ambiente vêm do gateway de cartão. */
class WFMP_Gateway_Pix extends WFMP_Gateway_Base {

	protected const READY = true;

	public function __construct() {
		$this->id                 = 'dw_mercadopago_pix';
		$this->icon               = self::icon_url( 'pix' );
		$this->method_title       = __( 'Mercado Pago — Pix', 'wooflow-mercadopago' );
		$this->method_description = __( 'Pix com QR Code e confirmação pelo webhook do Mercado Pago.', 'wooflow-mercadopago' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();
		$this->load_common();

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields(): void {
		$common = $this->common_fields(
			__( 'Pix', 'wooflow-mercadopago' ),
			__( 'O QR Code aparece depois que você confirmar o pedido.', 'wooflow-mercadopago' ),
			__( 'Ativar Pix Mercado Pago', 'wooflow-mercadopago' )
		);

		$this->form_fields = array(
			'enabled'          => $common['enabled'],
			'title'            => $common['title'],
			'description'      => $common['description'],
			'pix_expires_in'   => array(
				'title'             => __( 'Validade do Pix (minutos)', 'wooflow-mercadopago' ),
				'type'              => 'number',
				'description'       => __( 'De 30 minutos a 30 dias (43200). Depois disso o pedido é cancelado.', 'wooflow-mercadopago' ),
				'default'           => '1440',
				'custom_attributes' => array(
					'min'  => '30',
					'max'  => '43200',
					'step' => '1',
				),
			),
			'debug'            => $this->debug_field(),
		);
	}
	protected function info_text(): string {
		return __( 'Ao finalizar o pedido, será gerado um QR Code para pagamento via Pix.', 'wooflow-mercadopago' );
	}

	/** Pix só vale em reais e com valor de pelo menos R$ 0,01. */
	public function is_available() {
		if ( 'BRL' !== get_woocommerce_currency() ) {
			return false;
		}
		return parent::is_available();
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'Pedido não encontrado.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$cents   = WFMP_API::to_cents( $order->get_total() );
		$minutes = (int) $this->get_option( 'pix_expires_in', '1440' );
		$payer   = WFMP_Customer::payer_from_order( $order );
		if ( ! is_email( $payer['email'] ) ) {
			wc_add_notice( __( 'Informe um e-mail válido para pagar com Pix.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}

		// A tentativa só sobe depois de uma recusa; repetir a mesma devolve o mesmo pedido, sem cobrar duas vezes.
		$attempt = max( 1, (int) $order->get_meta( '_mercadopago_attempt' ) );
		$key     = WFMP_API::idempotency_key( $order->get_id(), 'pix' . $cents, $attempt );

		try {
			$mp = WFMP_API::account()->create_order( WFMP_Payload::pix( $order->get_id(), $cents, $payer, $minutes ), $key );
		} catch ( WFMP_Exception $e ) {
			$order->update_meta_data( '_mercadopago_attempt', (string) ( $attempt + 1 ) );
			$order->save();
			WFMP_Logger::log( sprintf( 'Pedido %d: criação do Pix falhou: %s', $order->get_id(), $e->getMessage() ), 'error' );
			wc_add_notice(
				$e->is_safe_for_customer() ? $e->getMessage() : __( 'Não foi possível gerar o Pix agora. Tente novamente em instantes.', 'wooflow-mercadopago' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		WFMP_Sync::adopt( $order, $mp );
		$order->update_meta_data( WFMP_Sync::META_METHOD, 'pix' );
		$order->save();
		$state = WFMP_Sync::apply( $order, $mp, 'checkout' );

		// Sem QR ou cobrança recusada/cancelada: sobe a tentativa para a próxima usar outra chave de idempotência.
		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'O Mercado Pago não devolveu o QR Code. Tente novamente.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}
		$failed_state = in_array( $state, array( 'failed', 'cancelled', 'skipped' ), true );
		if ( $failed_state || '' === (string) $order->get_meta( '_mercadopago_pix_qr_code' ) ) {
			$order->update_meta_data( '_mercadopago_attempt', (string) ( $attempt + 1 ) );
			$order->save();
			wc_add_notice(
				$failed_state
					? __( 'Não foi possível gerar o Pix agora. Tente novamente em instantes.', 'wooflow-mercadopago' )
					: __( 'O Mercado Pago não devolveu o QR Code. Tente novamente.', 'wooflow-mercadopago' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		if ( $order->has_status( 'pending' ) ) {
			$order->update_status( 'on-hold', __( 'Mercado Pago: aguardando o pagamento do Pix.', 'wooflow-mercadopago' ) );
		}
		$expires = (int) $order->get_meta( WFMP_Sync::META_PIX_EXPIRES );
		WFMP_Pix_Expiry::schedule( $order->get_id(), $expires > 0 ? $expires : time() + $minutes * 60 );

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
