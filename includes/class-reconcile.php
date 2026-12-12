<?php
defined( 'ABSPATH' ) || exit;

/**
 * Reconciliação: pedido aguardando pagamento cujo webhook se perdeu.
 *
 * De hora em hora consulta a Orders dos pedidos `on-hold`/`pending` deste
 * plugin e aplica o resultado pelo mesmo caminho do webhook (`WFMP_Sync`).
 * Segura a conexão por pouco tempo: orçamento de segundos e teto de pedidos por
 * rodada; o resto fica para a rodada seguinte (cada pedido é consultado no
 * máximo a cada 30 minutos). API fora do ar: para a rodada, sem marcar ninguém.
 */
class WFMP_Reconcile {

	public const HOOK = 'wfmp_reconcile';

	private const META_CHECKED = '_mercadopago_checked';
	private const MIN_AGE      = 600;      // O webhook costuma chegar antes: não consulta pedido com menos de 10 min.
	private const RECHECK      = 1800;     // Cada pedido, no máximo a cada 30 min.
	private const MAX_AGE      = 3888000;  // 45 dias: depois disso o pedido não se reconcilia sozinho.
	private const MAX_ORDERS   = 20;
	private const BUDGET       = 15;       // Segundos por rodada.

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ) );
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::HOOK );
		}
	}

	/** Remove os eventos do plugin (desativação e desinstalação). */
	public static function clear_events(): void {
		wp_clear_scheduled_hook( self::HOOK );
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( WFMP_Pix_Expiry::HOOK );
		}
	}

	/**
	 * Função pura: este pedido está na hora de ser consultado?
	 *
	 * @param int $created Criação do pedido (timestamp).
	 * @param int $checked Última consulta da reconciliação (0 = nunca).
	 */
	public static function is_due( int $created, int $checked, int $now ): bool {
		if ( $created <= 0 || $now - $created < self::MIN_AGE || $now - $created > self::MAX_AGE ) {
			return false;
		}
		return 0 === $checked || $now - $checked >= self::RECHECK;
	}

	public static function run(): void {
		$started = microtime( true );
		$now     = time();
		$orders  = wc_get_orders(
			array(
				'type'           => 'shop_order',
				'status'         => array( 'on-hold', 'pending' ),
				'payment_method' => array( 'dw_mercadopago', 'dw_mercadopago_pix', 'dw_mercadopago_boleto' ),
				'date_created'   => ( $now - self::MAX_AGE ) . '...' . ( $now - self::MIN_AGE ),
				'orderby'        => 'date',
				'order'          => 'ASC',
				'limit'          => 200,
			)
		);

		$done = 0;
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || ! WFMP_Sync::is_ours( $order ) ) {
				continue;
			}
			$created = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
			if ( ! self::is_due( $created, (int) $order->get_meta( self::META_CHECKED ), $now ) ) {
				continue;
			}
			// Corta depois de pelo menos um pedido; o resto espera a próxima rodada.
			if ( $done >= 1 && ( $done >= self::MAX_ORDERS || microtime( true ) - $started > self::BUDGET ) ) {
				break;
			}

			try {
				$state = WFMP_Sync::refresh( $order, 'reconcile' );
			} catch ( WFMP_Exception $e ) {
				WFMP_Logger::log( sprintf( 'Reconciliação parada no pedido %d: %s', $order->get_id(), $e->getMessage() ), 'warning' );
				return;
			}
			if ( 'locked' === $state ) {
				continue;
			}
			++$done;
			$fresh = wc_get_order( $order->get_id() );
			if ( $fresh instanceof WC_Order ) {
				$fresh->update_meta_data( self::META_CHECKED, (string) time() );
				$fresh->save();
			}
			if ( 'paid' === $state ) {
				WFMP_Logger::log( sprintf( 'Pedido %d: pagamento recuperado pela reconciliação (webhook não chegou).', $order->get_id() ), 'warning' );
			}
		}
	}
}
