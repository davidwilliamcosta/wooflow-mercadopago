<?php
defined( 'ABSPATH' ) || exit;

/**
 * Cartão de crédito. Dono das credenciais dos três métodos: Pix e boleto leem
 * o access token e o ambiente deste gateway (`WFMP_API::account_token()`).
 */
class WFMP_Gateway extends WFMP_Gateway_Base {

	protected const READY = true;

	public function __construct() {
		$this->id                 = 'dw_mercadopago';
		$this->icon               = self::icon_url( 'card' );
		$this->method_title       = __( 'Mercado Pago — Cartão de crédito', 'wooflow-mercadopago' );
		$this->method_description = __( 'Cartão pela API de pedidos do Mercado Pago. As credenciais deste método valem também para Pix e boleto.', 'wooflow-mercadopago' );
		$this->has_fields         = true;
		$this->supports           = array( 'products', 'refunds' );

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
			'max_installments' => array(
				'title'             => __( 'Máximo de parcelas', 'wooflow-mercadopago' ),
				'type'              => 'number',
				'description'       => __( 'De 1 a 12. Quem define as parcelas sem juros e os juros do parcelamento é a sua conta do Mercado Pago; aqui você só limita quantas aparecem.', 'wooflow-mercadopago' ),
				'default'           => '12',
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '12',
					'step' => '1',
				),
			),
			'three_ds'       => array(
				'title'       => __( 'Autenticação 3DS', 'wooflow-mercadopago' ),
				'type'        => 'select',
				'description' => __( 'Com "Quando houver risco", o banco pode pedir uma confirmação ao comprador em uma janela dentro da página de obrigado, e a responsabilidade por fraude passa para o banco. Com "Nunca", o pagamento segue sem essa etapa.', 'wooflow-mercadopago' ),
				'default'     => 'on_fraud_risk',
				'options'     => array(
					'on_fraud_risk' => __( 'Quando houver risco (recomendado)', 'wooflow-mercadopago' ),
					'never'         => __( 'Nunca', 'wooflow-mercadopago' ),
				),
			),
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
		if ( ! in_array( $settings['three_ds'] ?? '', WFMP_Payload::THREEDS_MODES, true ) ) {
			$settings['three_ds'] = 'on_fraud_risk';
		}
		$settings['max_installments'] = (string) max( 1, min( 12, (int) ( $settings['max_installments'] ?? 12 ) ) );
		return $settings;
	}

	public function max_installments(): int {
		return max( 1, min( 12, (int) $this->get_option( 'max_installments', '12' ) ) );
	}

	/** Cartão só vale em reais e com a chave pública informada (o formulário roda no navegador). */
	public function is_available() {
		if ( 'BRL' !== get_woocommerce_currency() || ! WFMP_Card_Form::usable() ) {
			return false;
		}
		return parent::is_available();
	}

	public function payment_fields(): void {
		$description = trim( (string) $this->get_description() );
		if ( '' !== $description ) {
			echo '<div class="wfmp-card__description">' . wp_kses_post( wpautop( wptexturize( $description ) ) ) . '</div>';
		}
		echo WFMP_Card_Form::markup( 'production' !== WFMP_API::environment() && current_user_can( 'manage_woocommerce' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- marcação própria, já escapada.
	}

	/**
	 * Cobra o cartão com o token gerado no navegador.
	 *
	 * Idempotência: a chave só muda depois de uma recusa; reenviar o mesmo
	 * pedido (clique duplo, falha de rede) devolve o mesmo resultado e não
	 * cobra duas vezes. Se o pedido já tem um pedido no Mercado Pago pago ou em
	 * andamento, ele é reconsultado em vez de criado de novo.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			wc_add_notice( __( 'Pedido não encontrado.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$existing = $this->resume_existing( $order );
		if ( null !== $existing ) {
			return $existing;
		}

		$in = WFMP_Card_Form::request( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- o WooCommerce confere o nonce do checkout.
		if ( '' === $in['token'] || '' === $in['method_id'] ) {
			wc_add_notice( __( 'Não foi possível ler os dados do cartão. Atualize a página e tente de novo.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$payer = WFMP_Customer::payer_from_order( $order );
		if ( ! is_email( $payer['email'] ) ) {
			wc_add_notice( __( 'Informe um e-mail válido para pagar com cartão.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}

		$cents        = WFMP_API::to_cents( $order->get_total() );
		$installments = WFMP_Messages::clamp_installments( $in['installments'], $this->max_installments() );
		$attempt      = max( 1, (int) $order->get_meta( '_mercadopago_attempt' ) );
		$key          = WFMP_API::idempotency_key( $order->get_id(), 'card' . $cents, $attempt );

		try {
			$mp = WFMP_API::account()->create_order(
				WFMP_Payload::card( $order->get_id(), $cents, $payer, $in['token'], $in['method_id'], $in['type'], $installments, (string) $this->get_option( 'three_ds', 'on_fraud_risk' ) ),
				$key,
				$in['device']
			);
		} catch ( WFMP_Exception $e ) {
			return $this->fail( $order, $attempt, $e );
		}

		$order->update_meta_data( WFMP_Sync::META_METHOD, 'card' );
		$order->update_meta_data( '_mercadopago_card_brand', $in['method_id'] );
		$order->update_meta_data( '_mercadopago_installments', (string) $installments );
		$order->save();
		return $this->conclude( $order, $mp, $attempt );
	}

	/**
	 * Pedido que já tem cobrança no Mercado Pago: reconsulta e segue (pago ou em
	 * andamento) ou limpa o vínculo (recusado, cancelado) para uma nova tentativa.
	 *
	 * @return array<string,string>|null Resposta do `process_payment`, ou null para cobrar de novo.
	 */
	private function resume_existing( WC_Order $order ): ?array {
		$mp_id = (string) $order->get_meta( WFMP_Sync::META_ORDER_ID );
		if ( '' === $mp_id ) {
			return null;
		}
		try {
			$mp = WFMP_API::account()->get_order( $mp_id );
		} catch ( WFMP_Exception $e ) {
			wc_add_notice( __( 'Não foi possível confirmar o pagamento deste pedido agora. Aguarde um instante e tente de novo.', 'wooflow-mercadopago' ), 'error' );
			return array( 'result' => 'fail' );
		}
		if ( in_array( WFMP_Status::state( $mp ), array( 'paid', 'pending' ), true ) ) {
			return $this->conclude( $order, $mp, max( 1, (int) $order->get_meta( '_mercadopago_attempt' ) ) );
		}
		foreach ( array( WFMP_Sync::META_ORDER_ID, WFMP_Sync::META_PAYMENT_ID, WFMP_Sync::META_STATUS, '_mercadopago_3ds_url' ) as $meta ) {
			$order->delete_meta_data( $meta );
		}
		$order->save();
		return null;
	}

	/** Aplica a resposta da Orders e decide o que o comprador vê. @param array<string,mixed> $mp @return array<string,string> */
	private function conclude( WC_Order $order, array $mp, int $attempt ): array {
		$state = WFMP_Sync::apply( $order, $mp, 'checkout' );
		$order = wc_get_order( $order->get_id() );
		if ( ! $order instanceof WC_Order ) {
			return array( 'result' => 'fail' );
		}

		if ( 'failed' === $state || 'cancelled' === $state || 'ignore' === $state || 'skipped' === $state ) {
			$detail = WFMP_Status::detail( $mp );
			$order->update_meta_data( '_mercadopago_attempt', (string) ( $attempt + 1 ) );
			$order->save();
			WFMP_Logger::log( sprintf( 'Pedido %d: cartão não aprovado (%s).', $order->get_id(), $detail ), 'warning' );
			wc_add_notice( WFMP_Messages::decline( $detail ), 'error' );
			return array( 'result' => 'fail' );
		}

		$challenge = WFMP_Status::challenge_url( $mp );
		if ( '' !== $challenge ) {
			$order->update_meta_data( '_mercadopago_3ds_url', $challenge );
			$order->save();
		}

		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/** Falha ao criar a cobrança: recusa (402), pedido inválido (4xx) ou erro técnico. @return array<string,string> */
	private function fail( WC_Order $order, int $attempt, WFMP_Exception $e ): array {
		$data = $e->data();
		if ( $e->is_declined() && $data ) {
			return $this->conclude( $order, $data, $attempt );
		}

		// Erro de rede ou 5xx: a mesma chave segue valendo, e a repetição não cobra duas vezes.
		if ( $e->http_status() >= 400 && $e->http_status() < 500 ) {
			$order->update_meta_data( '_mercadopago_attempt', (string) ( $attempt + 1 ) );
			$order->save();
		}
		WFMP_Logger::log( sprintf( 'Pedido %d: criação do pagamento com cartão falhou: %s', $order->get_id(), $e->getMessage() ), 'error' );
		wc_add_notice(
			$e->is_safe_for_customer() ? $e->getMessage() : __( 'Não foi possível processar o cartão agora. Tente novamente em instantes.', 'wooflow-mercadopago' ),
			'error'
		);
		return array( 'result' => 'fail' );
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
