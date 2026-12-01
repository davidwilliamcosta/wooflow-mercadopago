<?php
defined( 'ABSPATH' ) || exit;

/** Boleto. Credenciais e ambiente vêm do gateway de cartão. Cobrança na Fase 4. */
class WFMP_Gateway_Boleto extends WFMP_Gateway_Base {

	public function __construct() {
		$this->id                 = 'dw_mercadopago_boleto';
		$this->method_title       = __( 'Mercado Pago — Boleto', 'wooflow-mercadopago' );
		$this->method_description = __( 'Boleto bancário com confirmação pelo webhook do Mercado Pago.', 'wooflow-mercadopago' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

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
				'description'       => __( 'De 1 a 30 dias corridos depois do pedido.', 'wooflow-mercadopago' ),
				'default'           => '3',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '30',
					'step' => '1',
				),
			),
			'debug'           => $this->debug_field(),
		);
	}
}
