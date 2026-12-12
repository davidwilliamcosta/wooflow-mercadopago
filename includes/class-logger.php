<?php
defined( 'ABSPATH' ) || exit;

/**
 * Log no WooCommerce → Status → Logs (fonte `wooflow-mercadopago`).
 *
 * Erro e aviso sempre; o resto só com "Log de depuração" ligado em algum dos
 * métodos. Toda mensagem passa por `redact()`: token, CVV, CPF/CNPJ, e-mail e
 * número de cartão nunca vão para o arquivo.
 */
class WFMP_Logger {

	/** @var WC_Logger_Interface|null */
	private static $logger = null;

	public static function log( string $message, string $level = 'info' ): void {
		if ( ! self::should_log( $level ) ) {
			return;
		}
		try {
			if ( ! self::$logger && function_exists( 'wc_get_logger' ) ) {
				$candidate = wc_get_logger();
				if ( interface_exists( 'WC_Logger_Interface' ) && $candidate instanceof WC_Logger_Interface ) {
					self::$logger = $candidate;
				}
			}
			if ( ! self::$logger ) {
				return;
			}
			self::$logger->log( $level, self::redact( $message ), array( 'source' => 'wooflow-mercadopago' ) );
		} catch ( \Throwable $e ) {
			// Outro plugin que troca o sistema de log do WooCommerce nunca pode derrubar checkout ou webhook.
		}
	}

	/** Limpa a referência em cache (útil nos testes puros). */
	public static function reset(): void {
		self::$logger = null;
	}

	private static function should_log( string $level ): bool {
		if ( in_array( $level, array( 'error', 'warning' ), true ) ) {
			return true;
		}
		foreach ( array(
			'woocommerce_dw_mercadopago_settings',
			'woocommerce_dw_mercadopago_pix_settings',
			'woocommerce_dw_mercadopago_boleto_settings',
		) as $option_name ) {
			$settings = get_option( $option_name, array() );
			if ( is_array( $settings ) && 'yes' === ( $settings['debug'] ?? 'no' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Remove o que não pode ficar em arquivo de log. Público para o teste puro. */
	public static function redact( string $message ): string {
		$patterns = array(
			// Access token do Mercado Pago (APP_USR-… / TEST-…), com ou sem "Bearer".
			'/Bearer\s+[A-Za-z0-9\-._~+\/=]+/i'                                    => 'Bearer [redacted]',
			'/\b(?:APP_USR|TEST)-[A-Za-z0-9\-_]{8,}/'                              => '[redacted_token]',
			'/("?(?:access_token|token|secret|client_secret)"?\s*[:=]\s*"?)[^",\s&]+/i' => '$1[redacted]',
			'/("?(?:cvv|cvc|security_code|securityCode)"?\s*[:=]\s*"?)[^",\s]+/i'  => '$1[redacted]',
			'/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}/'                    => '[redacted_email]',
			'/\b[0-9A-Za-z]{2}\.[0-9A-Za-z]{3}\.[0-9A-Za-z]{3}\/[0-9A-Za-z]{4}-\d{2}\b/' => '[redacted_cnpj]',
			'/(?<![A-Za-z0-9])(?!(?:ORD|PAY|REF))(?=[0-9A-Z]{0,11}[A-Z])[0-9A-Z]{12}\d{2}(?![A-Za-z0-9])/' => '[redacted_cnpj]',
			'/(?<![A-Za-z0-9])\d{14}(?![A-Za-z0-9])/'                                 => '[redacted_cnpj]',
			'/\b\d{3}\.\d{3}\.\d{3}-\d{2}\b/'                                        => '[redacted_cpf]',
			'/(?<![A-Za-z0-9])\d{11}(?![A-Za-z0-9])/'                                 => '[redacted_cpf]',
			'/\b\d(?:[ -]?\d){12,18}\b/'                                           => '[redacted_pan]',
		);
		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $message );
	}
}
