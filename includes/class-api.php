<?php
defined( 'ABSPATH' ) || exit;

/**
 * Erro da API do Mercado Pago ou de transporte.
 *
 * `safe_for_customer`: a mensagem pode ser mostrada no checkout (valor mínimo,
 * dado do cliente). `declined`: recusa do pagamento, não falha técnica.
 */
class WFMP_Exception extends Exception {

	public function __construct(
		string $message,
		private bool $safe_for_customer = false,
		private bool $declined = false,
		private int $http_status = 0,
		private array $data = array()
	) {
		parent::__construct( $message );
	}

	public function is_safe_for_customer(): bool {
		return $this->safe_for_customer;
	}

	public function is_declined(): bool {
		return $this->declined;
	}

	public function http_status(): int {
		return $this->http_status;
	}

	/** Pedido completo que a Orders devolve junto com a recusa (HTTP 402), ou vazio. @return array<string,mixed> */
	public function data(): array {
		return $this->data;
	}
}

/**
 * Cliente da API de pedidos (Orders) do Mercado Pago.
 *
 * Host fixo `api.mercadopago.com`: o ambiente de teste é decidido pela
 * credencial, não pelo host (confirmar na Fase 0). Sem SDK: `wp_remote_request`.
 *
 * Fase 1: só o transporte (cabeçalhos, idempotência, mapeamento de erro) e as
 * três chamadas da Orders (criar, consultar, reembolsar) mais `/users/me` para
 * o diagnóstico. Os montadores de payload (Pix, boleto, cartão) entram nas
 * fases 2 a 4, depois de a Fase 0 fechar as incógnitas da API.
 */
class WFMP_API {

	public const BASE_URL = 'https://api.mercadopago.com';

	/**
	 * Transporte substituível pelo teste puro: `fn( string $method, string $url, array $args ): array|WP_Error`,
	 * mesmo contrato do `wp_remote_request()`.
	 *
	 * @var callable|null
	 */
	public static $transport = null;

	private string $token;

	public function __construct( string $token ) {
		$this->token = trim( $token );
	}

	/** Cliente com a credencial salva no cartão (dono das credenciais dos três métodos). */
	public static function account(): self {
		return new self( self::account_token() );
	}

	/** Access token salvo no cartão (vale para os três métodos). */
	public static function account_token(): string {
		return self::setting( 'access_token' );
	}

	/** Chave pública salva no cartão. */
	public static function public_key(): string {
		return self::setting( 'public_key' );
	}

	/**
	 * Segredo do webhook do ambiente escolhido: o Mercado Pago gera um segredo
	 * para o modo de teste e outro para produção, e cada notificação vem
	 * assinada com o do seu modo.
	 */
	public static function webhook_secret(): string {
		return self::setting( 'production' === self::environment() ? 'webhook_secret_prod' : 'webhook_secret_test' );
	}

	private static function setting( string $key ): string {
		$settings = get_option( 'woocommerce_dw_mercadopago_settings', array() );
		return is_array( $settings ) ? trim( (string) ( $settings[ $key ] ?? '' ) ) : '';
	}

	public static function environment(): string {
		return 'production' === self::setting( 'environment' ) ? 'production' : 'sandbox';
	}

	/** Valor em centavos: a Orders recebe string decimal, mas o cálculo interno é em inteiro. */
	public static function to_cents( $amount ): int {
		return (int) round( (float) ( function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $amount ) : $amount ) * 100 );
	}

	/** Valor decimal em string, como a Orders pede (`"100.50"`). */
	public static function format_amount( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}

	/** Minutos → duração ISO-8601 que a Orders aceita (`PT30M`, `PT1H30M`, `P1DT2H`, `P30D`). */
	public static function iso_duration( int $minutes ): string {
		$minutes = max( 1, $minutes );
		$days    = intdiv( $minutes, 1440 );
		$hours   = intdiv( $minutes % 1440, 60 );
		$mins    = $minutes % 60;
		$out     = 'P' . ( $days ? $days . 'D' : '' );
		if ( $hours || $mins ) {
			$out .= 'T' . ( $hours ? $hours . 'H' : '' ) . ( $mins ? $mins . 'M' : '' );
		}
		return $out;
	}

	/**
	 * Chave de idempotência: `mp.<pedido>.<tipo>.<tentativa>` (1–128 caracteres).
	 * A tentativa só sobe depois de uma recusa; repetir a mesma tentativa devolve
	 * o mesmo pedido em vez de cobrar duas vezes.
	 */
	public static function idempotency_key( int $order_id, string $type, int $attempt = 1 ): string {
		$type = preg_replace( '/[^a-z0-9_]/', '', strtolower( $type ) );
		return substr( sprintf( 'mp.%d.%s.%d', $order_id, '' !== $type ? $type : 'order', max( 1, $attempt ) ), 0, 128 );
	}

	/**
	 * @param array<string,mixed> $payload Corpo da Orders.
	 * @return array<string,mixed>
	 */
	public function create_order( array $payload, string $idempotency_key, string $device_session_id = '' ): array {
		return $this->request( 'POST', '/v1/orders', $payload, $idempotency_key, $device_session_id );
	}

	/** @return array<string,mixed> */
	public function get_order( string $order_id ): array {
		return $this->request( 'GET', '/v1/orders/' . self::path_id( $order_id ) );
	}

	/**
	 * Reembolso total (sem `$cents`) ou parcial.
	 *
	 * O corpo do reembolso parcial da Orders (lista de pagamentos com valor) é
	 * confirmado na Fase 0; até lá o chamador passa o corpo pronto.
	 *
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	public function refund_order( string $order_id, array $body, string $idempotency_key ): array {
		return $this->request( 'POST', '/v1/orders/' . self::path_id( $order_id ) . '/refund', $body, $idempotency_key );
	}

	/** Cancela um pedido ainda pendente (Pix/boleto não pago). Resposta: o pedido, `canceled`. @return array<string,mixed> */
	public function cancel_order( string $order_id, string $idempotency_key ): array {
		return $this->request( 'POST', '/v1/orders/' . self::path_id( $order_id ) . '/cancel', array(), $idempotency_key );
	}

	/** Dono da credencial (diagnóstico). @return array<string,mixed> */
	public function me(): array {
		return $this->request( 'GET', '/users/me' );
	}

	/** Id da Orders vira segmento de URL: só letras, números e hífen. */
	private static function path_id( string $id ): string {
		$id = trim( $id );
		if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', $id ) ) {
			throw new WFMP_Exception( 'Identificador de pedido do Mercado Pago inválido.' );
		}
		return rawurlencode( $id );
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array<string,mixed>
	 */
	public function request( string $method, string $path, ?array $body = null, string $idempotency_key = '', string $device_session_id = '' ): array {
		if ( '' === $this->token ) {
			throw new WFMP_Exception( __( 'O access token do Mercado Pago não está configurado.', 'wooflow-mercadopago' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- mensagem da exceção; quem a mostra escapa (wc_add_notice/esc_html).
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $this->token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		);
		if ( '' !== $idempotency_key ) {
			$headers['X-Idempotency-Key'] = $idempotency_key;
		}
		// Identificador do dispositivo (security.js) para o antifraude: só letras, números e hífen.
		$device_session_id = preg_replace( '/[^A-Za-z0-9_\-]/', '', $device_session_id );
		if ( '' !== $device_session_id && strlen( $device_session_id ) <= 300 ) {
			$headers['X-meli-session-id'] = $device_session_id;
		}

		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => $headers,
		);
		if ( null !== $body ) {
			// Corpo vazio é `{}`: um array PHP vazio viraria `[]`, que a Orders não aceita.
			$args['body'] = array() === $body ? '{}' : (string) wp_json_encode( $body );
		}

		$url      = self::BASE_URL . $path;
		$response = is_callable( self::$transport )
			? call_user_func( self::$transport, $method, $url, $args )
			: wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			WFMP_Logger::log( sprintf( '%s %s falhou: %s', $method, $path, $response->get_error_message() ), 'error' );
			throw new WFMP_Exception( __( 'Não foi possível falar com o Mercado Pago agora. Tente novamente.', 'wooflow-mercadopago' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- mensagem da exceção; quem a mostra escapa (wc_add_notice/esc_html).
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$raw     = (string) wp_remote_retrieve_body( $response );
		$decoded = '' !== $raw ? json_decode( $raw, true ) : array();
		$decoded = is_array( $decoded ) ? $decoded : array();

		WFMP_Logger::log( sprintf( '%s %s -> %d', $method, $path, $status ) );

		if ( $status >= 200 && $status < 300 ) {
			return $decoded;
		}

		WFMP_Logger::log( sprintf( '%s %s -> %d %s', $method, $path, $status, $raw ), 'error' );
		throw self::error_from( $status, $decoded ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- mensagem da exceção; quem a mostra escapa (wc_add_notice/esc_html).
	}

	/**
	 * Erro da API → exceção. A Orders devolve `errors[]` (`code`, `message`,
	 * `details[]`); a API antiga devolve `message`/`cause`. Lê as duas formas.
	 *
	 * @param array<string,mixed> $decoded
	 */
	public static function error_from( int $status, array $decoded ): WFMP_Exception {
		if ( 401 === $status || 403 === $status ) {
			return new WFMP_Exception(
				__( 'O Mercado Pago recusou a credencial. Confira o access token e se as credenciais de produção foram ativadas.', 'wooflow-mercadopago' ),
				false,
				false,
				$status
			);
		}

		$detail = '';
		if ( isset( $decoded['errors'][0] ) && is_array( $decoded['errors'][0] ) ) {
			$first  = $decoded['errors'][0];
			$detail = (string) ( $first['message'] ?? $first['code'] ?? '' );
			if ( ! empty( $first['details'][0] ) && is_string( $first['details'][0] ) ) {
				$detail .= ' (' . $first['details'][0] . ')';
			}
		} elseif ( isset( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			$detail = $decoded['message'];
		}

		$message = '' !== $detail
			/* translators: %s: mensagem devolvida pelo Mercado Pago. */
			? sprintf( __( 'O Mercado Pago recusou a operação: %s', 'wooflow-mercadopago' ), $detail )
			: __( 'O Mercado Pago recusou a operação.', 'wooflow-mercadopago' );

		$data = isset( $decoded['data'] ) && is_array( $decoded['data'] ) ? $decoded['data'] : array();
		return new WFMP_Exception( $message, false, 402 === $status, $status, $data );
	}
}
