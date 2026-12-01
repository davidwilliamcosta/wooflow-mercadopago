<?php
defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Checkout em blocos: cartão, Pix e boleto registrados no mesmo script.
 * A marcação do cartão vem do PHP (`WFMP_Card_Form::markup()`), a mesma do
 * checkout clássico.
 */
class WFMP_Blocks_Assets {

	/** @return array<int,string> */
	public static function handles(): array {
		WFMP_Card_Form::register_vendor_scripts();

		if ( ! wp_script_is( 'wfmp-card', 'registered' ) ) {
			wp_register_script( 'wfmp-card', WFMP_URL . 'assets/js/card-form.js', array( WFMP_Card_Form::SDK_HANDLE, WFMP_Card_Form::SECURITY_HANDLE ), WFMP_VERSION, true );
		}
		if ( ! wp_script_is( 'wfmp-blocks', 'registered' ) ) {
			wp_register_script(
				'wfmp-blocks',
				WFMP_URL . 'assets/js/blocks.js',
				array( 'wfmp-card', 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
				WFMP_VERSION,
				true
			);
		}
		wp_enqueue_style( 'wfmp-checkout', WFMP_URL . 'assets/css/checkout.css', array(), WFMP_VERSION );
		return array( 'wfmp-blocks' );
	}
}

/** Base: lê as opções do gateway e só se oferece se ele estiver disponível. */
abstract class WFMP_Blocks_Method extends AbstractPaymentMethodType {

	public function initialize(): void {
		$settings       = get_option( 'woocommerce_' . $this->name . '_settings', array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	public function is_active(): bool {
		if ( 'yes' !== ( $this->settings['enabled'] ?? 'no' ) ) {
			return false;
		}
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways() ) {
			return false;
		}
		$all = WC()->payment_gateways()->payment_gateways();
		return isset( $all[ $this->name ] ) && $all[ $this->name ]->is_available();
	}

	public function get_payment_method_script_handles(): array {
		return WFMP_Blocks_Assets::handles();
	}

	/** @return array<string,mixed> */
	protected function common( string $default_title ): array {
		return array(
			'title'       => (string) ( $this->settings['title'] ?? $default_title ),
			'description' => wp_strip_all_tags( (string) ( $this->settings['description'] ?? '' ) ),
			'supports'    => array( 'products' ),
		);
	}
}

class WFMP_Blocks_Card extends WFMP_Blocks_Method {

	protected $name = 'dw_mercadopago';

	public function get_payment_method_data(): array {
		$sandbox = 'production' !== WFMP_API::environment();
		return $this->common( __( 'Cartão de crédito', 'wooflow-mercadopago' ) ) + array(
			'card'   => true,
			'markup' => WFMP_Card_Form::markup( $sandbox && current_user_can( 'manage_woocommerce' ) ),
			'config' => WFMP_Card_Form::config(),
		);
	}
}

class WFMP_Blocks_Pix extends WFMP_Blocks_Method {

	protected $name = 'dw_mercadopago_pix';

	public function get_payment_method_data(): array {
		return $this->common( __( 'Pix', 'wooflow-mercadopago' ) );
	}
}

class WFMP_Blocks_Boleto extends WFMP_Blocks_Method {

	protected $name = 'dw_mercadopago_boleto';

	public function get_payment_method_data(): array {
		return $this->common( __( 'Boleto bancário', 'wooflow-mercadopago' ) );
	}
}
