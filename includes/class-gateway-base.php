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
}
