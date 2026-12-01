<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cartão de crédito. Dono das credenciais dos três métodos: Pix e boleto leem
 * o access token e o ambiente deste gateway (`WFMP_API::account_token()`).
 */
class WFMP_Gateway extends WFMP_Gateway_Base {

	public function __construct() {
		$this->id                 = 'dw_mercadopago';
		$this->method_title       = __( 'Mercado Pago — Cartão de crédito', 'wooflow-mercadopago' );
		$this->method_description = __( 'Cartão pela API de pedidos do Mercado Pago. As credenciais deste método valem também para Pix e boleto.', 'wooflow-mercadopago' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();
		$this->load_common();

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_filter( 'woocommerce_settings_api_sanitized_fields_' . $this->id, array( $this, 'apply_save_defaults' ) );
	}

	public function init_form_fields(): void {
		$common = $this->common_fields(
			__( 'Cartão de crédito', 'wooflow-mercadopago' ),
			__( 'Pague com cartão de crédito de forma segura.', 'wooflow-mercadopago' ),
			__( 'Ativar cartão de crédito Mercado Pago', 'wooflow-mercadopago' )
		);

		$this->form_fields = array(
			'enabled'        => $common['enabled'],
			'environment'    => array(
				'title'       => __( 'Ambiente', 'wooflow-mercadopago' ),
				'type'        => 'select',
				'description' => __( 'Teste ou produção. Vale também para Pix e boleto. As credenciais de produção precisam estar ativadas na sua conta do Mercado Pago.', 'wooflow-mercadopago' ),
				'default'     => 'sandbox',
				'options'     => array(
					'sandbox'    => __( 'Teste', 'wooflow-mercadopago' ),
					'production' => __( 'Produção', 'wooflow-mercadopago' ),
				),
			),
			'title'          => $common['title'],
			'description'    => $common['description'],
			'access_token'   => array(
				'title'       => __( 'Access token', 'wooflow-mercadopago' ),
				'type'        => 'password',
				'description' => __( 'Mercado Pago → Suas integrações → sua aplicação → Credenciais. Fica só no servidor.', 'wooflow-mercadopago' ),
			),
			'public_key'     => array(
				'title'       => __( 'Chave pública', 'wooflow-mercadopago' ),
				'type'        => 'text',
				'description' => __( 'Usada no navegador para gerar o token do cartão. Não é segredo.', 'wooflow-mercadopago' ),
			),
			'webhook_secret_test' => array(
				'title'       => __( 'Segredo do webhook (teste)', 'wooflow-mercadopago' ),
				'type'        => 'password',
				'description' => __( 'Suas integrações → Webhooks → modo de teste → Assinatura secreta. O plugin confere a assinatura de cada notificação com ele.', 'wooflow-mercadopago' ),
			),
			'webhook_secret_prod' => array(
				'title'       => __( 'Segredo do webhook (produção)', 'wooflow-mercadopago' ),
				'type'        => 'password',
				'description' => __( 'Suas integrações → Webhooks → modo de produção → Assinatura secreta. Teste e produção têm segredos diferentes.', 'wooflow-mercadopago' ),
			),
			'debug'          => $this->debug_field(),
		);
	}

	/**
	 * Ambiente válido entra no mesmo save do WooCommerce (filtro dos campos já
	 * sanitizados): uma gravação por salvar, sem `update_option()` extra.
	 *
	 * @param mixed $settings Campos sanitizados, na forma que o WooCommerce grava.
	 * @return mixed
	 */
	public function apply_save_defaults( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		if ( ! in_array( $settings['environment'] ?? '', array( 'sandbox', 'production' ), true ) ) {
			$settings['environment'] = 'sandbox';
		}
		return $settings;
	}

	/**
	 * Itens do diagnóstico (contrato `wfa_payment_providers`, ação `diagnostics`).
	 * Nunca devolve valor de chave.
	 *
	 * @return array<int,array{id:string,label:string,status:string,detail:string}>
	 */
	public static function diagnostics(): array {
		$checks = array();
		$token  = WFMP_API::account_token();

		$checks[] = array(
			'id'     => 'access_token',
			'label'  => __( 'Access token', 'wooflow-mercadopago' ),
			'status' => '' !== $token ? 'ok' : 'error',
			'detail' => '' !== $token ? __( 'informado.', 'wooflow-mercadopago' ) : __( 'vazio. Cole o access token da sua aplicação.', 'wooflow-mercadopago' ),
		);

		$public_key = WFMP_API::public_key();
		$checks[]   = array(
			'id'     => 'public_key',
			'label'  => __( 'Chave pública', 'wooflow-mercadopago' ),
			'status' => '' !== $public_key ? 'ok' : 'warn',
			'detail' => '' !== $public_key ? __( 'informada.', 'wooflow-mercadopago' ) : __( 'vazia. O cartão precisa dela no navegador.', 'wooflow-mercadopago' ),
		);

		$secret   = WFMP_API::webhook_secret();
		$mode     = 'production' === WFMP_API::environment() ? __( 'produção', 'wooflow-mercadopago' ) : __( 'teste', 'wooflow-mercadopago' );
		$checks[] = array(
			'id'     => 'webhook_secret',
			'label'  => __( 'Segredo do webhook', 'wooflow-mercadopago' ),
			'status' => '' !== $secret ? 'ok' : 'warn',
			'detail' => '' !== $secret
				/* translators: %s: ambiente (teste ou produção). */
				? sprintf( __( 'informado para o ambiente de %s.', 'wooflow-mercadopago' ), $mode )
				/* translators: %s: ambiente (teste ou produção). */
				: sprintf( __( 'vazio para o ambiente de %s. Sem ele o plugin não confirma pagamentos pelo webhook.', 'wooflow-mercadopago' ), $mode ),
		);

		$checks[] = array(
			'id'     => 'https',
			'label'  => __( 'Site em HTTPS', 'wooflow-mercadopago' ),
			'status' => is_ssl() || 0 === strpos( home_url(), 'https://' ) ? 'ok' : 'warn',
			'detail' => 0 === strpos( home_url(), 'https://' )
				? __( 'sim.', 'wooflow-mercadopago' )
				: __( 'não. O Mercado Pago exige SSL para ativar as credenciais de produção.', 'wooflow-mercadopago' ),
		);

		if ( '' !== $token ) {
			try {
				WFMP_API::account()->me();
				$checks[] = array(
					'id'     => 'credential',
					'label'  => __( 'Credencial aceita pela API', 'wooflow-mercadopago' ),
					'status' => 'ok',
					'detail' => __( 'o Mercado Pago reconheceu o access token.', 'wooflow-mercadopago' ),
				);
			} catch ( WFMP_Exception $e ) {
				$checks[] = array(
					'id'     => 'credential',
					'label'  => __( 'Credencial aceita pela API', 'wooflow-mercadopago' ),
					'status' => 'error',
					'detail' => $e->getMessage(),
				);
			}
		}

		$checks[] = self::coexistence_check();
		return $checks;
	}

	/**
	 * Convivência com o plugin oficial: sem ids nem metas em comum, mas dois
	 * Mercado Pago ligados no checkout confundem o cliente. Só avisa.
	 *
	 * @return array{id:string,label:string,status:string,detail:string}
	 */
	private static function coexistence_check(): array {
		$official = array();
		if ( function_exists( 'WC' ) && WC() && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
				if ( 0 === strpos( (string) $id, 'woo-mercado-pago-' ) && 'yes' === ( $gateway->enabled ?? 'no' ) ) {
					$official[] = (string) $id;
				}
			}
		}
		return array(
			'id'     => 'coexistence',
			'label'  => __( 'Plugin oficial do Mercado Pago', 'wooflow-mercadopago' ),
			'status' => $official ? 'warn' : 'ok',
			'detail' => $official
				? __( 'o plugin oficial também tem formas de pagamento ligadas. Deixe só um dos dois no checkout.', 'wooflow-mercadopago' )
				: __( 'nenhuma forma de pagamento do plugin oficial está ligada.', 'wooflow-mercadopago' ),
		);
	}
}
