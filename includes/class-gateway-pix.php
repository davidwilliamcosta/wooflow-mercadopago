<?php
defined( 'ABSPATH' ) || exit;

/** Pix. Credenciais e ambiente vêm do gateway de cartão. Cobrança na Fase 2. */
class WFMP_Gateway_Pix extends WFMP_Gateway_Base {

	public function __construct() {
		$this->id                 = 'dw_mercadopago_pix';
		$this->method_title       = __( 'Mercado Pago — Pix', 'wooflow-mercadopago' );
		$this->method_description = __( 'Pix com QR Code e confirmação pelo webhook do Mercado Pago.', 'wooflow-mercadopago' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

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
}
