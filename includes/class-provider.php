<?php
defined( 'ABSPATH' ) || exit;

/**
 * Contrato `wfa_payment_providers` (v1): diz ao painel WooFlow, se ele estiver
 * instalado, como configurar cartão, Pix e boleto sem sair do painel.
 *
 * O plugin é independente: sem o WooFlow ninguém escuta o filtro e a
 * configuração segue pela tela do WooCommerce. O painel chama estes callbacks
 * depois de conferir a permissão do usuário; aqui não há checagem de capacidade
 * de propósito (nenhuma rota própria é aberta).
 *
 * Gravação: monta o formulário completo (o `process_admin_options()` do
 * WooCommerce grava vazio o campo ausente, então o que não veio volta como está
 * salvo) e entrega ao gateway por `set_post_data()`. Passa pela validação e
 * pelo filtro de campos sanitizados e grava a option uma vez. Nunca dispara o
 * gancho clássico de salvar.
 *
 * Os ids dos gateways (`dw_mercadopago*`) nunca começam com `woo-mercado-pago-`:
 * esse prefixo é do plugin oficial e é como o painel o reconhece.
 */
class WFMP_Provider {

	private const CONTRACT = 1;

	/** Tipos do `form_fields` do WooCommerce → tipos do contrato. */
	private const TYPES = array(
		'text'     => 'text',
		'textarea' => 'textarea',
		'password' => 'password',
		'number'   => 'number',
		'select'   => 'select',
		'checkbox' => 'toggle',
	);

	public static function register(): void {
		add_filter( 'wfa_payment_providers', array( self::class, 'filter' ), 10, 2 );
	}

	/**
	 * @param mixed $providers
	 * @param mixed $context   `[ 'contract' => [ versões que o painel entende ] ]`.
	 * @return mixed
	 */
	public static function filter( $providers, $context = array() ) {
		$accepted = is_array( $context ) && isset( $context['contract'] ) ? (array) $context['contract'] : array( self::CONTRACT );
		if ( ! is_array( $providers ) || ! in_array( self::CONTRACT, array_map( 'intval', $accepted ), true ) ) {
			return $providers;
		}

		$providers[] = array(
			'contract' => self::CONTRACT,
			'id'       => 'wooflow_mercadopago',
			'label'    => 'Mercado Pago',
			'methods'  => self::methods(),
			'read'     => array( self::class, 'read' ),
			'save'     => array( self::class, 'save' ),
			'health'   => array( self::class, 'health' ),
			'actions'  => array(
				'diagnostics' => array(
					'label' => __( 'Executar diagnóstico', 'wooflow-mercadopago' ),
					'run'   => array( self::class, 'run_diagnostics' ),
				),
			),
		);
		return $providers;
	}

	/** @return array<int,array<string,mixed>> */
	private static function methods(): array {
		return array(
			array(
				'gateway_id' => 'dw_mercadopago',
				'label'      => __( 'Mercado Pago — Cartão de crédito', 'wooflow-mercadopago' ),
				'groups'     => array(
					array(
						'title'  => __( 'Ambiente e credenciais', 'wooflow-mercadopago' ),
						'fields' => array(
							self::field( 'dw_mercadopago', 'environment' ),
							self::field( 'dw_mercadopago', 'access_token' ),
							self::field( 'dw_mercadopago', 'public_key' ),
							self::field( 'dw_mercadopago', 'webhook_secret_test' ),
							self::field( 'dw_mercadopago', 'webhook_secret_prod' ),
						),
					),
					array(
						'title'  => __( 'O que o cliente vê', 'wooflow-mercadopago' ),
						'fields' => array(
							self::field( 'dw_mercadopago', 'title' ),
							self::field( 'dw_mercadopago', 'description' ),
						),
					),
					array(
						'title'  => __( 'Diagnóstico', 'wooflow-mercadopago' ),
						'fields' => array(
							self::field( 'dw_mercadopago', 'debug' ),
							array(
								'key'         => 'diagnostics',
								'type'        => 'action',
								'action'      => 'diagnostics',
								'label'       => __( 'Diagnóstico', 'wooflow-mercadopago' ),
								'description' => __( 'Testa o access token, a chave pública, o segredo do webhook e o SSL.', 'wooflow-mercadopago' ),
							),
						),
					),
				),
			),
			array(
				'gateway_id' => 'dw_mercadopago_pix',
				'label'      => __( 'Mercado Pago — Pix', 'wooflow-mercadopago' ),
				'groups'     => array(
					array(
						'title'  => '',
						'fields' => array(
							self::field( 'dw_mercadopago_pix', 'title' ),
							self::field( 'dw_mercadopago_pix', 'description' ),
							self::field( 'dw_mercadopago_pix', 'pix_expires_in' ),
							self::field( 'dw_mercadopago_pix', 'debug' ),
						),
					),
				),
			),
			array(
				'gateway_id' => 'dw_mercadopago_boleto',
				'label'      => __( 'Mercado Pago — Boleto', 'wooflow-mercadopago' ),
				'groups'     => array(
					array(
						'title'  => '',
						'fields' => array(
							self::field( 'dw_mercadopago_boleto', 'title' ),
							self::field( 'dw_mercadopago_boleto', 'description' ),
							self::field( 'dw_mercadopago_boleto', 'boleto_due_days' ),
							self::field( 'dw_mercadopago_boleto', 'debug' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Campo do contrato a partir do `form_fields` do próprio gateway: rótulo,
	 * descrição e opções ficam num lugar só (o gateway), nas duas telas.
	 *
	 * @return array<string,mixed>
	 */
	private static function field( string $gateway_id, string $key ): array {
		$gateway = self::gateway( $gateway_id );
		$def     = $gateway ? ( $gateway->get_form_fields()[ $key ] ?? array() ) : array();
		$type    = self::TYPES[ $def['type'] ?? 'text' ] ?? 'text';

		$field = array(
			'key'         => $key,
			'type'        => $type,
			'label'       => (string) ( $def['title'] ?? $key ),
			'description' => (string) ( 'toggle' === $type ? ( $def['label'] ?? '' ) : ( $def['description'] ?? '' ) ),
		);
		if ( 'select' === $type ) {
			$field['options'] = array();
			foreach ( (array) ( $def['options'] ?? array() ) as $value => $label ) {
				$field['options'][] = array(
					'value' => (string) $value,
					'label' => (string) $label,
				);
			}
		}
		// Trocar o ambiente com pedido aguardando pagamento: o painel pede confirmação.
		if ( 'environment' === $key ) {
			$field['confirm_change'] = true;
		}
		return $field;
	}

	private static function gateway( string $id ): ?WC_Payment_Gateway {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways() ) {
			return null;
		}
		$all = WC()->payment_gateways()->payment_gateways();
		return isset( $all[ $id ] ) && $all[ $id ] instanceof WC_Payment_Gateway ? $all[ $id ] : null;
	}

	/**
	 * Valores atuais. Segredo sai como `{ set }`; o painel nunca recebe o token.
	 *
	 * @return array<string,mixed>
	 */
	public static function read( string $gateway_id ): array {
		$gateway = self::gateway( $gateway_id );
		if ( ! $gateway ) {
			return array();
		}

		$out = array();
		foreach ( $gateway->get_form_fields() as $key => $def ) {
			$type = $def['type'] ?? 'text';
			if ( 'title' === $type ) {
				continue;
			}
			$value = $gateway->get_option( $key );
			if ( 'password' === $type ) {
				$out[ $key ] = array( 'set' => '' !== trim( (string) $value ) );
			} elseif ( 'checkbox' === $type ) {
				$out[ $key ] = 'yes' === $value;
			} else {
				$out[ $key ] = is_scalar( $value ) ? (string) $value : '';
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $input Só chaves editáveis do formulário.
	 * @return true|array<string,string> true, ou erro por campo.
	 */
	public static function save( string $gateway_id, array $input ) {
		$gateway = self::gateway( $gateway_id );
		if ( ! $gateway ) {
			return array( '_' => __( 'Forma de pagamento não encontrada.', 'wooflow-mercadopago' ) );
		}

		$prefix = $gateway->get_field_key( '' );
		$post   = array();
		foreach ( $gateway->get_form_fields() as $key => $def ) {
			$type = $def['type'] ?? 'text';
			if ( 'title' === $type ) {
				continue;
			}
			$saved = $gateway->get_option( $key );
			// `enabled` nunca vem do painel de configuração: liga e desliga é outra rota.
			$sent  = 'enabled' !== $key && array_key_exists( $key, $input );
			$value = $sent ? $input[ $key ] : $saved;

			if ( 'checkbox' === $type ) {
				$on = $sent ? ( true === $value || in_array( $value, array( 1, '1', 'yes', 'true', 'on' ), true ) ) : ( 'yes' === $saved );
				if ( $on ) {
					$post[ $prefix . $key ] = '1';
				}
			} elseif ( 'password' === $type ) {
				// `null` = remover a credencial (o painel só manda com a permissão do Desenvolvedor);
				// em branco = manter a salva.
				$new = $sent && is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( $sent && null === $value ) {
					$post[ $prefix . $key ] = '';
				} else {
					$post[ $prefix . $key ] = wp_slash( '' !== $new ? $new : (string) $saved );
				}
			} else {
				$post[ $prefix . $key ] = wp_slash( is_scalar( $value ) ? (string) $value : (string) $saved );
			}
		}

		try {
			$gateway->set_post_data( $post );
			$gateway->process_admin_options();
		} catch ( Throwable $e ) {
			return array( '_' => __( 'O Mercado Pago recusou a alteração. Tente pela tela do WooCommerce.', 'wooflow-mercadopago' ) );
		} finally {
			$gateway->set_post_data( array() );
		}

		$errors = method_exists( $gateway, 'get_errors' ) ? (array) $gateway->get_errors() : array();
		if ( $errors ) {
			return array( '_' => wp_strip_all_tags( implode( ' ', $errors ) ) );
		}
		return true;
	}

	/**
	 * Estado do método para o painel: access token vazio ou ambiente de teste.
	 * O ambiente e a credencial são os do cartão, valem para os três métodos.
	 * Nunca devolve valor de chave.
	 *
	 * @return array{test_mode?:bool,missing_credentials?:bool,message?:string}
	 */
	public static function health( string $gateway_id ): array {
		if ( '' === WFMP_API::account_token() ) {
			return array(
				'missing_credentials' => true,
				'message'             => __( 'Mercado Pago: access token vazio.', 'wooflow-mercadopago' ),
			);
		}
		if ( 'production' !== WFMP_API::environment() ) {
			return array(
				'test_mode' => true,
				'message'   => __( 'Mercado Pago: ambiente de teste.', 'wooflow-mercadopago' ),
			);
		}
		return array();
	}

	/** @return array{checks:array<int,array<string,string>>} */
	public static function run_diagnostics( array $args = array() ): array {
		return array( 'checks' => WFMP_Gateway::diagnostics() );
	}
}
