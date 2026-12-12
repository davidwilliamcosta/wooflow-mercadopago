<?php
defined( 'ABSPATH' ) || exit;

/**
 * Expiração do Pix e do boleto: um evento único por pedido (Pix: vencimento do
 * QR; boleto: três dias depois do vencimento, que compensa com atraso).
 *
 * Antes de cancelar consulta a API (o webhook pode ter se perdido e o cliente
 * pago). Se ainda estiver pendente, cancela na Orders e só então o pedido do
 * Woo é cancelado, pelo mesmo caminho do webhook. API fora do ar: tenta de novo
 * em 10 minutos, sem cancelar às cegas.
 */
class WFMP_Pix_Expiry {

	public const HOOK  = 'wfmp_pix_expiry';
	private const RETRY = 600;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	public static function schedule( int $order_id, int $expires_at ): void {
		self::unschedule( $order_id );
		// Um minuto de folga: o Mercado Pago expira o QR um pouco depois do horário informado.
		wp_schedule_single_event( max( time() + 60, $expires_at + 60 ), self::HOOK, array( $order_id ) );
	}

	public static function unschedule( int $order_id ): void {
		wp_clear_scheduled_hook( self::HOOK, array( $order_id ) );
	}

	public static function run( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! WFMP_Sync::is_ours( $order ) || ! in_array( $order->get_payment_method(), array( 'dw_mercadopago_pix', 'dw_mercadopago_boleto' ), true ) ) {
			return;
		}
		if ( ! $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			return;
		}

		try {
			$state = WFMP_Sync::refresh( $order, 'cron' );
			if ( 'locked' === $state ) {
				wp_schedule_single_event( time() + self::RETRY, self::HOOK, array( (int) $order_id ) );
				return;
			}
			if ( 'pending' !== $state ) {
				return; // Pago, cancelado ou expirado pela API: o sync já cuidou.
			}
			$mp_id = (string) $order->get_meta( WFMP_Sync::META_ORDER_ID );
			$mp    = WFMP_API::account()->cancel_order( $mp_id, WFMP_API::idempotency_key( $order->get_id(), 'cancel' ) );
			WFMP_Sync::apply( $order, $mp, 'cron' );
		} catch ( WFMP_Exception $e ) {
			WFMP_Logger::log( sprintf( 'Pedido %d: expiração adiada: %s', $order->get_id(), $e->getMessage() ), 'warning' );
			wp_schedule_single_event( time() + self::RETRY, self::HOOK, array( (int) $order_id ) );
		}
	}
}
