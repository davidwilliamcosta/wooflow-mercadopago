<?php
defined( 'ABSPATH' ) || exit;

/**
 * Caixa "Mercado Pago" na tela do pedido: ids, status e o botão "Consultar
 * Mercado Pago", que reconsulta a API e aplica o resultado (útil quando o
 * webhook se perdeu).
 */
class WFMP_Admin_Order {

	private const ACTION = 'wfmp_sync_order';

	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add_box' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_sync' ) );
	}

	/** @param mixed $post_or_order */
	public static function add_box( $screen_id = '', $post_or_order = null ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : ( $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : null );
		if ( ! $order instanceof WC_Order || ! WFMP_Sync::is_ours( $order ) ) {
			return;
		}
		add_meta_box(
			'wfmp-order',
			__( 'Mercado Pago', 'wooflow-mercadopago' ),
			array( self::class, 'render' ),
			$screen_id,
			'side',
			'default'
		);
	}

	/** @param mixed $post_or_order */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( 'yes' === (string) $order->get_meta( WFMP_Sync::META_PAID_AFTER_CANCEL ) && $order->has_status( 'on-hold' ) ) {
			echo '<div class="notice notice-warning inline" style="margin:0 0 10px;padding:8px 10px"><p style="margin:0">'
				. esc_html__( 'Pagamento aprovado para um pedido que estava cancelado. Confira o estoque e decida entre liberar o pedido ou reembolsar o comprador.', 'wooflow-mercadopago' )
				. '</p></div>';
		}
		$rows = array(
			__( 'Pedido MP', 'wooflow-mercadopago' )    => (string) $order->get_meta( WFMP_Sync::META_ORDER_ID ),
			__( 'Pagamento', 'wooflow-mercadopago' )    => (string) $order->get_meta( WFMP_Sync::META_PAYMENT_ID ),
			__( 'Status', 'wooflow-mercadopago' )       => (string) $order->get_meta( WFMP_Sync::META_STATUS ),
			__( 'Reembolsado', 'wooflow-mercadopago' )  => '' !== (string) $order->get_meta( WFMP_Sync::META_REFUNDED )
				? wp_strip_all_tags( wc_price( (int) $order->get_meta( WFMP_Sync::META_REFUNDED ) / 100 ) )
				: '',
		);
		echo '<table style="width:100%;border-collapse:collapse">';
		foreach ( $rows as $label => $value ) {
			if ( '' === $value ) {
				continue;
			}
			echo '<tr><td style="padding:2px 0;color:#646970">' . esc_html( $label ) . '</td><td style="padding:2px 0;word-break:break-all"><code>' . esc_html( $value ) . '</code></td></tr>';
		}
		echo '</table>';

		if ( '' !== (string) $order->get_meta( WFMP_Sync::META_ORDER_ID ) ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'   => self::ACTION,
						'order_id' => $order->get_id(),
					),
					admin_url( 'admin-post.php' )
				),
				self::ACTION . '_' . $order->get_id()
			);
			echo '<p style="margin-bottom:0"><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Consultar Mercado Pago', 'wooflow-mercadopago' ) . '</a></p>';
		}
	}

	public static function handle_sync(): void {
		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		check_admin_referer( self::ACTION . '_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'wooflow-mercadopago' ), '', array( 'response' => 403 ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! WFMP_Sync::is_ours( $order ) ) {
			wp_die( esc_html__( 'Pedido não encontrado.', 'wooflow-mercadopago' ), '', array( 'response' => 404 ) );
		}

		try {
			$state = WFMP_Sync::refresh( $order, 'manual' );
			if ( 'locked' === $state ) {
				$order->add_order_note( __( 'Mercado Pago: o pedido está sendo atualizado agora. Tente consultar de novo em instantes.', 'wooflow-mercadopago' ), false, true );
			} else {
				$order->add_order_note( __( 'Mercado Pago: consulta manual feita.', 'wooflow-mercadopago' ), false, true );
			}
		} catch ( WFMP_Exception $e ) {
			$order->add_order_note( sprintf( /* translators: %s: erro. */ __( 'Mercado Pago: a consulta falhou: %s', 'wooflow-mercadopago' ), $e->getMessage() ), false, true );
		}
		wp_safe_redirect( $order->get_edit_order_url() );
		exit;
	}
}
