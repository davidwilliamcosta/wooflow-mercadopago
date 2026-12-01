<?php
/**
 * Plugin Name:       WooFlow Pagamentos para Mercado Pago
 * Plugin URI:        https://davidwilliam.studio/
 * Description:       Cartão, Pix e boleto no WooCommerce pela API de pedidos (Orders) do Mercado Pago. Plugin independente, sem vínculo com o Mercado Pago. Configurável inteiro pelo painel WooFlow.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            David William da Costa
 * Author URI:        https://davidwilliam.studio/
 * License:           GPL-2.0-or-later
 * Text Domain:       wooflow-mercadopago
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * Em desenvolvimento (Fase 2: Pix). Cartão e boleto aparecem na lista, mas ainda
 * não cobram. Plano: docs/PLANO-wooflow-mercadopago.md
 * do repositório wooflow-admin.
 */

defined( 'ABSPATH' ) || exit;

define( 'WFMP_VERSION', '0.2.0' );
define( 'WFMP_FILE', __FILE__ );
define( 'WFMP_PATH', plugin_dir_path( __FILE__ ) );
define( 'WFMP_URL', plugin_dir_url( __FILE__ ) );

// HPOS: o plugin só usa a API de pedidos do WooCommerce (nada de get_post_meta em pedido).
// A compatibilidade com o checkout em blocos entra na Fase 3, junto com a integração em blocos.
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WFMP_FILE, true );
		}
	}
);

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'wooflow-mercadopago', false, dirname( plugin_basename( WFMP_FILE ) ) . '/languages' );
	}
);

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
	require_once WFMP_PATH . 'includes/class-status.php';
	require_once WFMP_PATH . 'includes/class-pix-expiry.php';
	require_once WFMP_PATH . 'includes/class-sync.php';
	require_once WFMP_PATH . 'includes/class-webhook.php';
	require_once WFMP_PATH . 'includes/class-instructions.php';
	require_once WFMP_PATH . 'includes/class-admin-order.php';
	require_once WFMP_PATH . 'includes/class-gateway-base.php';
	require_once WFMP_PATH . 'includes/class-gateway.php';
	require_once WFMP_PATH . 'includes/class-gateway-pix.php';
	require_once WFMP_PATH . 'includes/class-gateway-boleto.php';
	require_once WFMP_PATH . 'includes/class-provider.php';

	WFMP_Provider::register();
	WFMP_Webhook::register();
	WFMP_Pix_Expiry::register();
	WFMP_Instructions::register();
	WFMP_Admin_Order::register();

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
