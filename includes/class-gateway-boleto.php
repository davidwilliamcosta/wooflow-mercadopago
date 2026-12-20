<?php
defined( 'ABSPATH' ) || exit;

/** Boleto. Credenciais e ambiente vêm do gateway de cartão. */
class WFMP_Gateway_Boleto extends WFMP_Gateway_Base {

	protected const READY = true;

	public function __construct() {
		$this->id                 = 'dw_mercadopago_boleto';
		$this->icon               = self::icon_url( 'boleto' );
		$this->method_title       = __( 'Mercado Pago — Boleto', 'wooflow-mercadopago' );
		$this->method_description = __( 'Boleto bancário com confirmação pelo webhook do Mercado Pago. Só aparece no checkout em pedidos de R$ 4,00 ou mais (mínimo da API).', 'wooflow-mercadopago' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );

		$this->init_form_fields();
		$this->init_settings();
		$this->load_common();

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields(): void {
		$common = $this->common_fields(
			__( 'Boleto bancário', 'wooflow-mercadopago' ),
			__( 'O boleto aparece depois que você confirmar o pedido.', 'wooflow-mercadopago' ),
			__( 'Ativar boleto Mercado Pago', 'wooflow-mercadopago' )
		);

		$this->form_fields = array(
			'enabled'         => $common['enabled'],
			'title'           => $common['title'],
			'description'     => $common['description'],
			'boleto_due_days' => array(
				'title'             => __( 'Vencimento (dias)', 'wooflow-mercadopago' ),
				'type'              => 'number',
				'description'       => __( 'De 1 a 25 dias corridos depois do pedido. O Mercado Pago passa o vencimento para o próximo dia útil quando cair em fim de semana ou feriado. O boleto só aparece no checkout em pedidos de R$ 4,00 ou mais.', 'wooflow-mercadopago' ),
				'default'           => '3',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '25',
					'step' => '1',
				),
			),
			'debug'           => $this->debug_field(),
		);
	}

	/** Boleto só vale em reais e a partir do mínimo da Orders. */
	protected function info_text(): string {
		return __( 'Ao finalizar o pedido, o boleto será emitido com linha digitável e PDF. A compra é liberada depois da compensação.', 'wooflow-mercadopago' );
	}

	public function is_available() {
		if ( 'BRL' !== get_woocommerce_currency() ) {
			return false;
		}
		$total = function_exists( 'WC' ) && WC()->cart ? (float) WC()->cart->get_total( 'edit' ) : 0.0;
		if ( $total > 0 && WFMP_API::to_cents( $total ) < WFMP_Payload::BOLETO_MIN_CENTS ) {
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

		$cents = WFMP_API::to_cents( $order->get_total() );
		if ( $cents < WFMP_Payload::BOLETO_MIN_CENTS ) {
			wc_add_notice( __( 'O boleto do Mercado Pago só vale a partir de R$ 4,00. Escolha outra forma de pagamento.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$payer = WFMP_Customer::payer_from_order( $order );
		if ( ! is_email( $payer['email'] ) ) {
			wc_add_notice( __( 'Informe um e-mail válido para pagar com boleto.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}
		if ( empty( $payer['identification'] ) ) {
			wc_add_notice( __( 'Informe um CPF ou CNPJ válido para gerar o boleto.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}
		$billing = WFMP_Customer::boleto_address( $order );
		if ( $billing['missing'] ) {
			wc_add_notice(
				sprintf(
					/* translators: %s: lista de campos, ex.: "CEP, bairro" */
					__( 'Para gerar o boleto, complete o endereço de cobrança: %s.', 'wooflow-mercadopago' ),
					implode( ', ', $billing['missing'] )
				),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		$days    = max( 1, min( WFMP_Payload::BOLETO_MAX_DAYS, (int) $this->get_option( 'boleto_due_days', '3' ) ) );
		$attempt = max( 1, (int) $order->get_meta( '_mercadopago_attempt' ) );
		$key     = WFMP_API::idempotency_key( $order->get_id(), 'boleto' . $cents, $attempt );

		try {
			$mp = WFMP_API::account()->create_order( WFMP_Payload::boleto( $order->get_id(), $cents, $payer, $billing['address'], $days ), $key );
		} catch ( WFMP_Exception $e ) {
			$order->update_meta_data( '_mercadopago_attempt', (string) ( $attempt + 1 ) );
			$order->save();
			// A 402 devolve o pedido com o `status_detail` do pagamento: é o único rastro do motivo.
			$data    = $e->data();
			$pay     = $data['transactions']['payments'][0] ?? array();
			$reason  = is_array( $pay ) ? trim( ( $pay['status'] ?? '' ) . '/' . ( $pay['status_detail'] ?? '' ), '/' ) : '';
			WFMP_Logger::log(
				sprintf( 'Pedido %d: criação do boleto falhou (HTTP %d%s): %s', $order->get_id(), $e->http_status(), '' !== $reason ? ', ' . $reason : '', $e->getMessage() ),
				'error'
			);
			$order->add_order_note(
				sprintf(
					/* translators: %s: motivo devolvido pelo Mercado Pago. */
					__( 'Mercado Pago: não foi possível gerar o boleto. %s', 'wooflow-mercadopago' ),
					'' !== $reason ? $reason : $e->getMessage()
				)
			);
			wc_add_notice(
				$e->is_safe_for_customer() ? $e->getMessage() : WFMP_Messages::boleto_failure( 0 === $e->http_status() || $e->http_status() >= 500 ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		WFMP_Sync::adopt( $order, $mp );
		$order->update_meta_data( WFMP_Sync::META_METHOD, 'boleto' );
		$order->save();
		$state = WFMP_Sync::apply( $order, $mp, 'checkout' );

		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'O Mercado Pago não devolveu o boleto. Tente novamente.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}
		$failed_state = in_array( $state, array( 'failed', 'cancelled', 'skipped' ), true );
		if ( $failed_state || '' === (string) $order->get_meta( WFMP_Sync::META_BOLETO_URL ) ) {
			$order->update_meta_data( '_mercadopago_attempt', (string) ( $attempt + 1 ) );
			$order->save();
			wc_add_notice(
				$failed_state
					? WFMP_Messages::boleto_failure( false )
					: __( 'O Mercado Pago não devolveu o boleto. Tente novamente.', 'wooflow-mercadopago' ),
				'error'
			);
			return array( 'result' => 'fail' );
		}

		if ( $order->has_status( 'pending' ) ) {
			$order->update_status( 'on-hold', __( 'Mercado Pago: aguardando o pagamento do boleto.', 'wooflow-mercadopago' ) );
		}
		$due = (int) $order->get_meta( WFMP_Sync::META_BOLETO_DUE );
		// O boleto compensa até um dia útil depois do vencimento: a checagem de expiração vem com folga.
		WFMP_Pix_Expiry::schedule( $order->get_id(), ( $due > 0 ? $due : time() + $days * DAY_IN_SECONDS ) + 3 * DAY_IN_SECONDS );

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
