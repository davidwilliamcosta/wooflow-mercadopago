<?php
/**
 * Plugin Name:       WooFlow Pagamentos para Mercado Pago
 * Plugin URI:        https://davidwilliam.studio/
 * Description:       Cartão, Pix e boleto no WooCommerce pela API de pedidos (Orders) do Mercado Pago. Plugin independente, sem vínculo com o Mercado Pago. Configurável inteiro pelo painel WooFlow.
 * Version:           0.6.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            David William da Costa
 * Author URI:        https://davidwilliam.studio/
 * License:           GPL-2.0-or-later
 * Text Domain:       wooflow-mercadopago
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:  11.3
 * Update URI:        https://github.com/davidwilliamcosta/wooflow-mercadopago
 *
 * Cartão, Pix e boleto cobram pela Orders API. Atualizações pelas releases do
 * GitHub (includes/class-updater.php). Plano: docs/PLANO-wooflow-mercadopago.md
 * do repositório wooflow-admin.
 */

defined( 'ABSPATH' ) || exit;

define( 'WFMP_VERSION', '0.6.1' );
define( 'WFMP_FILE', __FILE__ );
define( 'WFMP_PATH', plugin_dir_path( __FILE__ ) );
define( 'WFMP_URL', plugin_dir_url( __FILE__ ) );

if ( ! function_exists( 'wfmp_fs' ) ) {
	/**
	 * Freemius (id 47200): distribuição e opt-in. Plugin grátis, sem planos; o Freemius não
	 * entrega atualização de plugin grátis, por isso elas vêm do GitHub (WFMP_Updater).
	 *
	 * @return Freemius
	 */
	function wfmp_fs() {
		global $wfmp_fs;

		if ( ! isset( $wfmp_fs ) ) {
			require_once WFMP_PATH . 'freemius/start.php';

			$wfmp_fs = fs_dynamic_init(
				array(
					'id'                  => '47200',
					'slug'                => 'wooflow-mercadopago',
					'type'                => 'plugin',
					'public_key'          => 'pk_02859cb5c19f96e1c6041dc2783a4',
					'is_premium'          => false,
					'has_premium_version' => false,
					'has_addons'          => false,
					'has_paid_plans'      => false,
					'is_org_compliant'    => false,
					'menu'                => array(
						'slug'    => 'wc-settings',
						'account' => false,
						'support' => false,
						'contact' => false,
						'pricing' => false,
					),
				)
			);
		}

		return $wfmp_fs;
	}

	wfmp_fs();
	do_action( 'wfmp_fs_loaded' );
}

/**
 * Limpeza na desinstalação. Com o Freemius o uninstall.php é proibido (conflita com o SDK):
 * o gancho `after_uninstall` roda no lugar. Só toca no que é deste plugin: options `dw_mercadopago*`
 * e metas `_mercadopago_*` (o plugin oficial usa `_mp_*`/`mp_*`; nada disso é apagado aqui).
 */
function wfmp_uninstall_cleanup(): void {
	global $wpdb;

	wp_clear_scheduled_hook( 'wfmp_reconcile' );
	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( 'wfmp_pix_expiry' );
	}

	delete_option( 'woocommerce_dw_mercadopago_settings' );
	delete_option( 'woocommerce_dw_mercadopago_pix_settings' );
	delete_option( 'woocommerce_dw_mercadopago_boleto_settings' );
	delete_option( 'wfmp_auto_update_default' );

	// Freios da consulta de pagamento pela página de obrigado e travas de sincronização.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_wfmp_' ) . '%', $wpdb->esc_like( '_transient_timeout_wfmp_' ) . '%', $wpdb->esc_like( '_wfmp_lock_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	$meta_like = $wpdb->esc_like( '_mercadopago_' ) . '%';
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $meta_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	$orders_meta = $wpdb->prefix . 'wc_orders_meta';
	$found       = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_meta ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $found === $orders_meta ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$orders_meta} WHERE meta_key LIKE %s", $meta_like ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
wfmp_fs()->add_action( 'after_uninstall', 'wfmp_uninstall_cleanup' );

// HPOS: o plugin só usa a API de pedidos do WooCommerce (nada de get_post_meta em pedido).
// Checkout em blocos: sem integração (o plugin vale para o checkout clássico e o do WooFlow Checkout).
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WFMP_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WFMP_FILE, false );
		}
	}
);

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'wooflow-mercadopago', false, dirname( plugin_basename( WFMP_FILE ) ) . '/languages' );
	}
);

// Desativar tira os eventos agendados (o Pix e o boleto pendentes voltam a ser reconciliados ao reativar).
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( 'wfmp_reconcile' );
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( 'wfmp_pix_expiry' );
		}
	}
);

// Atualizações pelo GitHub: fora do wfmp_init para funcionar mesmo com o WooCommerce desligado.
require_once WFMP_PATH . 'includes/class-updater.php';
WFMP_Updater::register();

add_action( 'plugins_loaded', 'wfmp_init', 11 );

function wfmp_init(): void {
	if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
		add_action(
			'admin_notices',
			static function (): void {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				echo '<div class="notice notice-error"><p>'
					. esc_html__( 'WooFlow Pagamentos para Mercado Pago requer o WooCommerce ativo.', 'wooflow-mercadopago' )
					. '</p></div>';
			}
		);
		return;
	}

	require_once WFMP_PATH . 'includes/class-logger.php';
	require_once WFMP_PATH . 'includes/class-api.php';
	require_once WFMP_PATH . 'includes/class-customer.php';
	require_once WFMP_PATH . 'includes/class-payload.php';
	require_once WFMP_PATH . 'includes/class-messages.php';
	require_once WFMP_PATH . 'includes/class-status.php';
	require_once WFMP_PATH . 'includes/class-pix-expiry.php';
	require_once WFMP_PATH . 'includes/class-sync.php';
	require_once WFMP_PATH . 'includes/class-reconcile.php';
	require_once WFMP_PATH . 'includes/class-webhook.php';
	require_once WFMP_PATH . 'includes/class-instructions.php';
	require_once WFMP_PATH . 'includes/class-admin-order.php';
	require_once WFMP_PATH . 'includes/class-card-form.php';
	require_once WFMP_PATH . 'includes/class-gateway-base.php';
	require_once WFMP_PATH . 'includes/class-gateway.php';
	require_once WFMP_PATH . 'includes/class-gateway-pix.php';
	require_once WFMP_PATH . 'includes/class-gateway-boleto.php';
	require_once WFMP_PATH . 'includes/class-provider.php';

	WFMP_Provider::register();
	WFMP_Sync::register();
	WFMP_Webhook::register();
	WFMP_Pix_Expiry::register();
	WFMP_Reconcile::register();
	WFMP_Instructions::register();
	WFMP_Admin_Order::register();
	WFMP_Card_Form::register();

	add_filter(
		'woocommerce_payment_gateways',
		static function ( array $gateways ): array {
			$gateways[] = 'WFMP_Gateway';
			$gateways[] = 'WFMP_Gateway_Pix';
			$gateways[] = 'WFMP_Gateway_Boleto';
			return $gateways;
		}
	);
}
