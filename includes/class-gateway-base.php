<?php
defined( 'ABSPATH' ) || exit;

/**
 * O que os três métodos (cartão, Pix, boleto) têm em comum: campos básicos,
 * leitura de opção e o freio enquanto o método ainda não cobra.
 *
 * Um método só aparece no checkout quando `READY` é verdadeiro. Cada fase vira
 * a chave do seu método (Pix na Fase 2, cartão na 3, boleto na 4); o lojista
 * pode ligar o interruptor antes, mas o método não é oferecido ao cliente.
 */
abstract class WFMP_Gateway_Base extends WC_Payment_Gateway {

	/** O método já cobra? Falso até a fase dele entrar. */
	protected const READY = false;

	public function is_available() {
		return static::READY && parent::is_available();
	}

	/** Texto de apoio abaixo da descrição, nos métodos sem campos (Pix e boleto). */
	protected function info_text(): string {
		return '';
	}

	/** Descrição em destaque e o aviso do método, no mesmo desenho do cartão. */
	public function payment_fields(): void {
		$description = trim( (string) $this->get_description() );
		if ( '' !== $description ) {
			echo '<div class="wfmp-card__description">' . wp_kses_post( wpautop( wptexturize( $description ) ) ) . '</div>';
		}
		$info = $this->info_text();
		if ( '' !== $info ) {
			echo '<p class="wfmp-info">' . esc_html( $info ) . '</p>';
		}
		echo '<p class="wfmp-card__footer">' . esc_html__( 'Pagamento 100% seguro via Mercado Pago', 'wooflow-mercadopago' ) . '</p>';
	}

	/** Endereço do ícone do método (card, pix ou boleto); o mesmo desenho da gaveta do painel. */
	protected static function icon_url( string $name ): string {
		return WFMP_URL . 'assets/img/icon/icon-' . $name . '.svg';
	}

	/** Campos comuns: ativar, título, descrição e log. Os demais métodos somam os seus. */
	protected function common_fields( string $default_title, string $default_description, string $enable_label ): array {
		return array(
			'enabled'     => array(
				'title'   => __( 'Ativar', 'wooflow-mercadopago' ),
				'type'    => 'checkbox',
				'label'   => $enable_label,
				'default' => 'no',
			),
			'title'       => array(
				'title'   => __( 'Título', 'wooflow-mercadopago' ),
				'type'    => 'text',
				'default' => $default_title,
			),
			'description' => array(
				'title'   => __( 'Descrição', 'wooflow-mercadopago' ),
				'type'    => 'textarea',
				'default' => $default_description,
			),
		);
	}

	protected function debug_field(): array {
		return array(
			'title'   => __( 'Log de depuração', 'wooflow-mercadopago' ),
			'type'    => 'checkbox',
			'label'   => __( 'Registrar detalhes em WooCommerce → Status → Logs (wooflow-mercadopago).', 'wooflow-mercadopago' ),
			'default' => 'no',
		);
	}

	protected function load_common(): void {
		$this->enabled     = $this->get_option( 'enabled' );
		$this->title       = $this->get_option( 'title', $this->method_title );
		$this->description = $this->get_option( 'description' );
	}

	/** Enquanto o método não cobra, o pedido não é criado: avisa em vez de fingir. */
	public function process_payment( $order_id ) {
		wc_add_notice( __( 'Esta forma de pagamento ainda não está disponível.', 'wooflow-mercadopago' ), 'error' );
		return array( 'result' => 'fail' );
	}

	/**
	 * Reembolso pelo painel do WooCommerce. Devolver `WP_Error` faz o WooCommerce
	 * descartar o registro de reembolso, então toda falha da API volta como erro.
	 *
	 * O valor entra em `_mercadopago_refunded_cents` ANTES da chamada: o webhook
	 * `refunded` que chega em seguida vê o valor já contado e não cria um segundo
	 * reembolso no Woo. Em falha, o valor volta ao que era.
	 *
	 * @param int        $order_id
	 * @param float|null $amount
	 * @param string     $reason
	 * @return bool|WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! WFMP_Sync::is_ours( $order ) ) {
			return new WP_Error( 'wfmp_refund', __( 'Pedido não encontrado.', 'wooflow-mercadopago' ) );
		}
		$cents = WFMP_API::to_cents( $amount );
		if ( $cents <= 0 ) {
			return new WP_Error( 'wfmp_refund', __( 'Informe um valor de reembolso maior que zero.', 'wooflow-mercadopago' ) );
		}

		$id   = $order->get_id();
		$lock = WFMP_Sync::acquire_lock( $id );
		if ( null === $lock ) {
			return new WP_Error( 'wfmp_refund', __( 'Este pedido está sendo atualizado agora. Tente o reembolso novamente em instantes.', 'wooflow-mercadopago' ) );
		}

		try {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order || ! WFMP_Sync::is_ours( $order ) ) {
				return new WP_Error( 'wfmp_refund', __( 'Pedido não encontrado.', 'wooflow-mercadopago' ) );
			}
			$mp_id   = (string) $order->get_meta( WFMP_Sync::META_ORDER_ID );
			$payment = (string) $order->get_meta( WFMP_Sync::META_PAYMENT_ID );
			if ( '' === $mp_id || '' === $payment ) {
				return new WP_Error( 'wfmp_refund', __( 'Este pedido não tem pagamento do Mercado Pago para reembolsar.', 'wooflow-mercadopago' ) );
			}

			$already = (int) $order->get_meta( WFMP_Sync::META_REFUNDED );
			if ( ! $order->is_paid() && ! $order->has_status( array( 'refunded' ) ) && 'yes' !== (string) $order->get_meta( WFMP_Sync::META_PAID_AFTER_CANCEL ) ) {
				return new WP_Error( 'wfmp_refund', __( 'O pagamento deste pedido ainda não foi confirmado.', 'wooflow-mercadopago' ) );
			}

			$attempt = max( 1, (int) $order->get_meta( '_mercadopago_refund_attempt' ) );
			$key     = WFMP_API::idempotency_key( $order->get_id(), sprintf( 'refund_%d_%d', $already, $cents ), $attempt );

			$order->update_meta_data( WFMP_Sync::META_REFUNDED, (string) ( $already + $cents ) );
			$order->save();

			$mp = array();
			try {
				$mp = WFMP_API::account()->refund_order( $mp_id, WFMP_Payload::refund( $payment, $cents ), $key );
				if ( WFMP_Status::refunded_cents( $mp ) < $already + $cents ) {
					throw new WFMP_Exception( __( 'O Mercado Pago não concluiu o reembolso.', 'wooflow-mercadopago' ) );
				}
			} catch ( WFMP_Exception $e ) {
				// 429, 5xx e timeout são ambíguos: o Mercado Pago pode ter concluído o estorno mesmo assim. Confere antes de falhar.
				$status    = $e->http_status();
				$ambiguous = 429 === $status || 0 === $status || $status >= 500;
				$done      = false;
				if ( $ambiguous ) {
					try {
						$mp   = WFMP_API::account()->get_order( $mp_id );
						$done = WFMP_Status::refunded_cents( $mp ) >= $already + $cents;
					} catch ( WFMP_Exception $ignored ) {
						$done = false;
					}
				}
				if ( ! $done ) {
					$order = wc_get_order( $order->get_id() );
					if ( $order instanceof WC_Order ) {
						$order->update_meta_data( WFMP_Sync::META_REFUNDED, (string) $already );
						// Na falha ambígua a mesma chave se repete: a Orders devolve o mesmo estorno, sem duplicar.
						if ( ! $ambiguous ) {
							$order->update_meta_data( '_mercadopago_refund_attempt', (string) ( $attempt + 1 ) );
						}
						$order->save();
					}
					WFMP_Logger::log( sprintf( 'Pedido %d: reembolso falhou: %s', $order_id, $e->getMessage() ), 'error' );
					return new WP_Error( 'wfmp_refund', $ambiguous ? WFMP_Messages::refund_busy() : $e->getMessage() );
				}
				WFMP_Logger::log( sprintf( 'Pedido %d: o Mercado Pago respondeu %d, mas o reembolso consta como concluído.', $order_id, $status ), 'warning' );
			}

			$refund_id = WFMP_Status::latest_refund_id( $mp );
			$order     = wc_get_order( $id );
			if ( $order instanceof WC_Order ) {
				$formatted = wp_strip_all_tags( wc_price( $cents / 100 ) );
				$order->add_order_note(
					'' !== $refund_id
						? sprintf(
							/* translators: 1: id do reembolso no Mercado Pago, 2: valor reembolsado. */
							__( 'Mercado Pago: reembolso %1$s de %2$s confirmado.', 'wooflow-mercadopago' ),
							$refund_id,
							$formatted
						)
						: sprintf(
							/* translators: %s: valor reembolsado. */
							__( 'Mercado Pago: reembolso de %s feito.', 'wooflow-mercadopago' ),
							$formatted
						)
				);
			}
			return true;
		} finally {
			WFMP_Sync::release_lock( $id, $lock );
		}
	}
}
