<?php
/**
 * Plugin Name:       WooFlow Pagamentos para Mercado Pago
 * Plugin URI:        https://davidwilliam.studio/
 * Description:       Cartão, Pix e boleto no WooCommerce pela API de pedidos (Orders) do Mercado Pago. Plugin independente, sem vínculo com o Mercado Pago. Configurável inteiro pelo painel WooFlow.
 * Version:           0.4.3
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            David William da Costa
 * Author URI:        https://davidwilliam.studio/
 * License:           GPL-2.0-or-later
 * Text Domain:       wooflow-mercadopago
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * Em desenvolvimento (Fase 4: boleto). Cartão, Pix e boleto cobram pela Orders
 * API. Plano: docs/PLANO-wooflow-mercadopago.md do repositório wooflow-admin.
 */

defined( 'ABSPATH' ) || exit;

define( 'WFMP_VERSION', '0.4.3' );
define( 'WFMP_FILE', __FILE__ );
define( 'WFMP_PATH', plugin_dir_path( __FILE__ ) );
define( 'WFMP_URL', plugin_dir_url( __FILE__ ) );

// HPOS: o plugin só usa a API de pedidos do WooCommerce (nada de get_post_meta em pedido).
// Checkout em blocos: cartão, Pix e boleto têm integração própria (includes/class-blocks.php).
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WFMP_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WFMP_FILE, true );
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
	WFMP_Webhook::register();
	WFMP_Pix_Expiry::register();
	WFMP_Reconcile::register();
	WFMP_Instructions::register();
	WFMP_Admin_Order::register();
	WFMP_Card_Form::register();

	// O WooCommerce pode ter disparado `woocommerce_blocks_loaded` antes deste ponto (prioridade 11).
	$register_blocks = static function (): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once WFMP_PATH . 'includes/class-blocks.php';
		add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( $registry ): void {
				$registry->register( new WFMP_Blocks_Card() );
				$registry->register( new WFMP_Blocks_Pix() );
				$registry->register( new WFMP_Blocks_Boleto() );
			}
		);
	};
	if ( did_action( 'woocommerce_blocks_loaded' ) ) {
		$register_blocks();
	} else {
		add_action( 'woocommerce_blocks_loaded', $register_blocks );
	}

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
