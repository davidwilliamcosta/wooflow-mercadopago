<?php
defined( 'ABSPATH' ) || exit;

/**
 * Formulário de cartão: a mesma marcação e a mesma configuração servem ao
 * checkout clássico e ao de blocos.
 *
 * Número, validade e CVV ficam em iframes do Mercado Pago (campos seguros):
 * o servidor da loja nunca vê o cartão, só o token de uso único.
 *
 * A marcação NÃO leva valor do pedido. O WooCommerce só troca o HTML de
 * pagamento quando ele muda; um valor ali apagaria o que o cliente digitou a
 * cada cupom ou frete. O valor chega ao script por outro caminho.
 */
class WFMP_Card_Form {

	public const SDK_HANDLE      = 'wfmp-mp-sdk';
	public const SECURITY_HANDLE = 'wfmp-mp-security';

	/** Campos que o navegador envia junto do pedido. */
	public const FIELDS = array( 'wfmp_token', 'wfmp_method_id', 'wfmp_type', 'wfmp_installments', 'wfmp_device' );

	public static function register(): void {
		add_filter( 'script_loader_tag', array( self::class, 'security_tag' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_classic' ) );
		add_filter( 'woocommerce_update_order_review_fragments', array( self::class, 'amount_fragment' ) );
	}

	/** O security.js do Mercado Pago lê o atributo `view` da própria tag. */
	public static function security_tag( $tag, $handle ) {
		if ( self::SECURITY_HANDLE === $handle && is_string( $tag ) && false === strpos( $tag, ' view=' ) ) {
			return str_replace( '<script ', '<script view="checkout" ', $tag );
		}
		return $tag;
	}

	/** Registra os scripts de terceiros (SDK e identificador do dispositivo). */
	public static function register_vendor_scripts(): void {
		if ( ! wp_script_is( self::SDK_HANDLE, 'registered' ) ) {
			wp_register_script( self::SDK_HANDLE, 'https://sdk.mercadopago.com/js/v2', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		}
		if ( ! wp_script_is( self::SECURITY_HANDLE, 'registered' ) ) {
			wp_register_script( self::SECURITY_HANDLE, 'https://www.mercadopago.com/v2/security.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		}
	}

	/** O cartão está pronto para cobrar? Chave pública e token preenchidos. */
	public static function usable(): bool {
		return '' !== WFMP_API::public_key() && '' !== WFMP_API::account_token();
	}

	/** Configuração para o script (sem segredo: a chave pública é feita para o navegador). @return array<string,mixed> */
	public static function config( ?WFMP_Gateway $gateway = null ): array {
		$gateway = $gateway ?: self::gateway();
		return array(
			'publicKey'       => WFMP_API::public_key(),
			'amount'          => self::current_amount_cents(),
			'maxInstallments' => $gateway ? $gateway->max_installments() : 12,
			'sandbox'         => 'production' !== WFMP_API::environment(),
			'strings'         => self::strings(),
		);
	}

	/** @return array<string,string> */
	public static function strings(): array {
		return array(
			'loading'  => __( 'Carregando o formulário do cartão…', 'wooflow-mercadopago' ),
			'loadFail' => __( 'Não foi possível carregar o formulário do cartão. Atualize a página e tente de novo.', 'wooflow-mercadopago' ),
			'generic'  => __( 'Confira os dados do cartão.', 'wooflow-mercadopago' ),
			'number'   => __( 'Confira o número do cartão.', 'wooflow-mercadopago' ),
			'expiry'   => __( 'Confira a validade do cartão.', 'wooflow-mercadopago' ),
			'cvv'      => __( 'Confira o código de segurança do cartão.', 'wooflow-mercadopago' ),
			'name'     => __( 'Informe o nome como está no cartão.', 'wooflow-mercadopago' ),
			'document' => __( 'Informe o CPF ou CNPJ do titular do cartão.', 'wooflow-mercadopago' ),
			'method'   => __( 'Não reconhecemos a bandeira do cartão. Confira o número.', 'wooflow-mercadopago' ),
			'choose'   => __( 'Escolha o número de parcelas.', 'wooflow-mercadopago' ),
			'detect'   => __( 'detectando...', 'wooflow-mercadopago' ),
			'brand'    => __( 'Bandeira:', 'wooflow-mercadopago' ),
		);
	}

	private static function gateway(): ?WFMP_Gateway {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways() ) {
			return null;
		}
		$all = WC()->payment_gateways()->payment_gateways();
		return isset( $all['dw_mercadopago'] ) && $all['dw_mercadopago'] instanceof WFMP_Gateway ? $all['dw_mercadopago'] : null;
	}

	/** Total a cobrar em centavos: carrinho no checkout, pedido na tela de pagar. */
	public static function current_amount_cents(): int {
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			return $order instanceof WC_Order ? WFMP_API::to_cents( $order->get_total() ) : 0;
		}
		if ( function_exists( 'WC' ) && WC() && WC()->cart ) {
			return WFMP_API::to_cents( WC()->cart->get_total( 'edit' ) );
		}
		return 0;
	}

	/**
	 * O total novo viaja na resposta do `update_order_review` (o script lê no
	 * evento `updated_checkout`). A chave não casa com nenhum elemento, então o
	 * WooCommerce não troca nada na página.
	 *
	 * @param mixed $fragments
	 * @return mixed
	 */
	public static function amount_fragment( $fragments ) {
		if ( is_array( $fragments ) ) {
			$fragments['wfmp-amount'] = (string) self::current_amount_cents();
		}
		return $fragments;
	}

	/** Bandeiras mostradas na marcação: id do Mercado Pago => nome e arquivo. @return array<string,array{name:string,file:string}> */
	public static function brands(): array {
		return array(
			'visa'  => array( 'name' => 'Visa', 'file' => 'visa.svg' ),
			'master' => array( 'name' => 'Mastercard', 'file' => 'mastercard.svg' ),
			'elo'   => array( 'name' => 'Elo', 'file' => 'elo.svg' ),
			'amex'  => array( 'name' => 'American Express', 'file' => 'amex.svg' ),
		);
	}

	/** Marcação do formulário. Sem valor, sem dado do pedido. */
	public static function markup( bool $sandbox = false ): string {
		$s     = self::strings();
		$req   = ' <span class="required" aria-hidden="true">*</span>';
		$cards = WFMP_URL . 'assets/img/cards/';
		ob_start();
		?>
		<div class="wfmp-card" data-wfmp-card>
			<?php if ( $sandbox ) : ?>
				<p class="wfmp-card__sandbox"><?php esc_html_e( 'Ambiente de teste: nenhuma cobrança real será feita.', 'wooflow-mercadopago' ); ?></p>
			<?php endif; ?>
			<div class="wfmp-card__brands" aria-label="<?php esc_attr_e( 'Bandeiras aceitas', 'wooflow-mercadopago' ); ?>">
				<?php foreach ( self::brands() as $id => $brand ) : ?>
					<span class="wfmp-card__brand" data-wfmp-brand="<?php echo esc_attr( $id ); ?>" title="<?php echo esc_attr( $brand['name'] ); ?>" style="background-image:url('<?php echo esc_url( $cards . $brand['file'] ); ?>')"></span>
				<?php endforeach; ?>
			</div>
			<div id="wfmp-card-form" class="wfmp-card__form">
				<div class="wfmp-card__row">
					<label for="wfmp-cardNumber"><?php esc_html_e( 'Número do cartão', 'wooflow-mercadopago' ); ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal. ?></label>
					<div id="wfmp-cardNumber" class="wfmp-card__secure"></div>
					<small class="wfmp-card__brand-label" data-wfmp-brand-label><?php echo esc_html( $s['brand'] . ' ' . $s['detect'] ); ?></small>
				</div>
				<div class="wfmp-card__row">
					<label for="wfmp-cardholderName"><?php esc_html_e( 'Nome impresso no cartão', 'wooflow-mercadopago' ); ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal. ?></label>
					<input id="wfmp-cardholderName" type="text" autocomplete="cc-name" maxlength="60" placeholder="<?php esc_attr_e( 'Nome do titular', 'wooflow-mercadopago' ); ?>">
				</div>
				<div class="wfmp-card__split">
					<div class="wfmp-card__row">
						<label for="wfmp-expirationDate"><?php esc_html_e( 'Vencimento', 'wooflow-mercadopago' ); ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal. ?></label>
						<div id="wfmp-expirationDate" class="wfmp-card__secure"></div>
					</div>
					<div class="wfmp-card__row">
						<label for="wfmp-securityCode"><?php esc_html_e( 'CVV', 'wooflow-mercadopago' ); ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal. ?></label>
						<div id="wfmp-securityCode" class="wfmp-card__secure"></div>
					</div>
				</div>
				<?php /* O documento do titular costuma ser o que o cliente já digitou no checkout: o script preenche e esconde; só reaparece se faltar ou se ele pedir outro. */ ?>
				<div class="wfmp-card__doc" data-wfmp-doc>
					<div class="wfmp-card__split">
						<div class="wfmp-card__row">
							<label for="wfmp-identificationType"><?php esc_html_e( 'Documento do titular', 'wooflow-mercadopago' ); ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal. ?></label>
							<select id="wfmp-identificationType"></select>
						</div>
						<div class="wfmp-card__row">
							<label for="wfmp-identificationNumber"><?php esc_html_e( 'Número', 'wooflow-mercadopago' ); ?><?php echo $req; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal. ?></label>
							<input id="wfmp-identificationNumber" type="text" inputmode="numeric" autocomplete="off" maxlength="18">
						</div>
					</div>
				</div>
				<p class="wfmp-card__doc-note" data-wfmp-doc-note hidden>
					<?php esc_html_e( 'Usaremos o CPF/CNPJ informado no checkout.', 'wooflow-mercadopago' ); ?>
					<button type="button" class="wfmp-card__link" data-wfmp-doc-other><?php esc_html_e( 'O titular do cartão é outra pessoa?', 'wooflow-mercadopago' ); ?></button>
				</p>
				<p class="wfmp-card__row wfmp-card__row--issuer" hidden>
					<label for="wfmp-issuer"><?php esc_html_e( 'Banco emissor', 'wooflow-mercadopago' ); ?></label>
					<select id="wfmp-issuer"></select>
				</p>
				<div class="wfmp-card__row">
					<label for="wfmp-installments"><?php esc_html_e( 'Parcelas', 'wooflow-mercadopago' ); ?></label>
					<select id="wfmp-installments"></select>
				</div>
			</div>
			<p class="wfmp-card__status" data-wfmp-status role="status" aria-live="polite"><?php echo esc_html( $s['loading'] ); ?></p>
			<p class="wfmp-card__errors" data-wfmp-errors role="alert" hidden></p>
			<p class="wfmp-card__footer"><?php esc_html_e( 'Pagamento 100% seguro via Mercado Pago', 'wooflow-mercadopago' ); ?></p>
			<input type="hidden" name="wfmp_token" value="">
			<input type="hidden" name="wfmp_method_id" value="">
			<input type="hidden" name="wfmp_type" value="">
			<input type="hidden" name="wfmp_installments" value="">
			<input type="hidden" name="wfmp_device" value="">
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/** Lê e saneia o que o navegador mandou. @param array<string,mixed> $src `$_POST`. @return array{token:string,method_id:string,type:string,installments:int,device:string} */
	public static function request( array $src ): array {
		$get = static function ( string $key ) use ( $src ): string {
			return isset( $src[ $key ] ) && is_scalar( $src[ $key ] ) ? trim( (string) wp_unslash( $src[ $key ] ) ) : '';
		};
		$type = $get( 'wfmp_type' );
		return array(
			'token'        => preg_replace( '/[^A-Za-z0-9_\-]/', '', $get( 'wfmp_token' ) ),
			'method_id'    => preg_replace( '/[^a-z0-9_]/', '', strtolower( $get( 'wfmp_method_id' ) ) ),
			'type'         => 'debit_card' === $type ? 'debit_card' : 'credit_card',
			'installments' => max( 1, (int) $get( 'wfmp_installments' ) ),
			'device'       => preg_replace( '/[^A-Za-z0-9_\-]/', '', $get( 'wfmp_device' ) ),
		);
	}

	/** Checkout clássico: carrega o formulário só onde ele aparece. */
	public static function enqueue_classic(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'has_block' ) && self::page_uses_blocks() ) ) {
			return;
		}
		// O visual (descrição, ícone, aviso) serve aos três métodos; os scripts, só ao cartão.
		wp_enqueue_style( 'wfmp-checkout', WFMP_URL . 'assets/css/checkout.css', array(), WFMP_VERSION );

		$gateway = self::gateway();
		if ( ! $gateway || 'yes' !== $gateway->enabled || ! self::usable() ) {
			return;
		}
		self::register_vendor_scripts();
		wp_enqueue_script( 'wfmp-card', WFMP_URL . 'assets/js/card-form.js', array( self::SDK_HANDLE, self::SECURITY_HANDLE ), WFMP_VERSION, true );
		wp_enqueue_script( 'wfmp-checkout', WFMP_URL . 'assets/js/checkout.js', array( 'jquery', 'wfmp-card' ), WFMP_VERSION, true );
		// `wp_localize_script` transformaria número em texto; o JSON inline mantém os tipos.
		wp_add_inline_script( 'wfmp-card', 'window.wfmpCard=' . wp_json_encode( self::config( $gateway ) ) . ';', 'before' );
	}

	private static function page_uses_blocks(): bool {
		$post = get_post();
		return $post instanceof WP_Post && has_block( 'woocommerce/checkout', $post );
	}
}
