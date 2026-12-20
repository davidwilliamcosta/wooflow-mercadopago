<?php
defined( 'ABSPATH' ) || exit;

/**
 * Webhook do Mercado Pago (`/?wc-api=dw_mercadopago_webhook`), tópico Orders.
 *
 * Fluxo: confere o método e o tamanho, valida `x-signature` com o segredo do
 * ambiente (provado com entregas reais em teste e produção), e só então
 * reconsulta `GET /v1/orders/{id}` e aplica o que a API disse. O corpo do
 * webhook nunca decide nada.
 *
 * Respostas: 401 assinatura inválida ou segredo não configurado; 405/413
 * requisição fora do padrão; 500 se a reconsulta falhar (o Mercado Pago
 * reenvia a cada 15 min); 200 em todo o resto, inclusive pedido não encontrado
 * (na API ou no Woo).
 */
class WFMP_Webhook {

	private const MAX_BODY = 1048576;

	public static function register(): void {
		add_action( 'woocommerce_api_dw_mercadopago_webhook', array( self::class, 'handle' ) );
	}

	public static function handle(): void {
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ); // phpcs:ignore WordPress.Security
		if ( 'POST' !== $method ) {
			self::respond( 405, 'method not allowed' );
		}

		$length = (int) ( $_SERVER['CONTENT_LENGTH'] ?? 0 ); // phpcs:ignore WordPress.Security
		if ( $length > self::MAX_BODY ) {
			self::respond( 413, 'payload too large' );
		}
		$raw = (string) file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 );
		if ( strlen( $raw ) > self::MAX_BODY ) {
			self::respond( 413, 'payload too large' );
		}

		$secret = WFMP_API::webhook_secret();
		if ( '' === $secret ) {
			WFMP_Logger::log( 'Webhook recebido, mas o segredo do ambiente não está configurado.', 'warning' );
			self::respond( 401, 'unauthorized' );
		}

		$query   = self::parse_query( (string) ( $_SERVER['QUERY_STRING'] ?? '' ) ); // phpcs:ignore WordPress.Security
		$body    = json_decode( $raw, true );
		$body    = is_array( $body ) ? $body : array();
		$data_id = (string) ( $query['data.id'] ?? ( $body['data']['id'] ?? '' ) );

		$verified = self::verify(
			$secret,
			(string) ( $_SERVER['HTTP_X_SIGNATURE'] ?? '' ), // phpcs:ignore WordPress.Security
			(string) ( $_SERVER['HTTP_X_REQUEST_ID'] ?? '' ), // phpcs:ignore WordPress.Security
			$data_id
		);
		if ( ! $verified ) {
			WFMP_Logger::log(
				sprintf(
					'Webhook com assinatura inválida (cabeçalho %s, x-request-id %s, data.id %s).',
					'' !== (string) ( $_SERVER['HTTP_X_SIGNATURE'] ?? '' ) ? 'presente' : 'ausente', // phpcs:ignore WordPress.Security
					'' !== (string) ( $_SERVER['HTTP_X_REQUEST_ID'] ?? '' ) ? 'presente' : 'ausente', // phpcs:ignore WordPress.Security
					'' !== $data_id ? 'presente' : 'ausente'
				),
				'warning'
			);
			self::respond( 401, 'invalid signature' );
		}

		$type = strtolower( (string) ( $body['type'] ?? ( $query['type'] ?? '' ) ) );
		if ( 'order' !== $type ) {
			self::respond( 200, 'ignored' );
		}

		// O manifesto vai em minúsculas; a API quer o id como nasceu (`ORD…`).
		$mp_id = (string) ( $body['data']['id'] ?? '' );
		if ( 0 !== strcasecmp( $mp_id, $data_id ) ) {
			$mp_id = strtoupper( $data_id );
		}

		try {
			$mp = WFMP_API::account()->get_order( $mp_id );
		} catch ( WFMP_Exception $e ) {
			if ( 404 === $e->http_status() ) {
				// Assinatura válida, mas a API não conhece o pedido (outra conta ou ambiente): reenviar não adianta.
				WFMP_Logger::log( sprintf( 'Webhook: %s não existe nesta conta.', $mp_id ), 'warning' );
				self::respond( 200, 'order not found' );
			}
			WFMP_Logger::log( 'Webhook: reconsulta falhou: ' . $e->getMessage(), 'error' );
			self::respond( 500, 'retry later' );
		}

		$order = self::find_order( $mp );
		if ( ! $order ) {
			WFMP_Logger::log( sprintf( 'Webhook: nenhum pedido do Woo para %s.', $mp_id ) );
			self::respond( 200, 'order not found' );
		}

		$state = WFMP_Sync::apply( $order, $mp, 'webhook' );
		if ( 'locked' === $state ) {
			self::respond( 500, 'order busy' );
		}
		self::respond( 200, 'ok' );
	}

	/** @param array<string,mixed> $mp */
	public static function find_order( array $mp ): ?WC_Order {
		$reference = (string) ( $mp['external_reference'] ?? '' );
		if ( '' !== $reference && ctype_digit( $reference ) && (int) $reference > 0 && (string) (int) $reference === $reference ) {
			$order = wc_get_order( (int) $reference );
			if ( $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ) {
				return $order;
			}
		}
		$mp_id = (string) ( $mp['id'] ?? '' );
		if ( '' === $mp_id ) {
			return null;
		}
		$found = wc_get_orders(
			array(
				'type'       => 'shop_order',
				'limit'      => 1,
				'meta_key'   => WFMP_Sync::META_ORDER_ID, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => $mp_id, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $found && $found[0] instanceof WC_Order ? $found[0] : null;
	}

	/**
	 * Query string crua → mapa, mantendo o ponto na chave. O PHP troca `data.id`
	 * por `data_id` em `$_GET`; o manifesto precisa do valor original.
	 *
	 * @return array<string,string>
	 */
	public static function parse_query( string $query ): array {
		$out = array();
		foreach ( explode( '&', $query ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			$parts = explode( '=', $pair, 2 );
			$key   = urldecode( $parts[0] );
			if ( ! array_key_exists( $key, $out ) ) {
				$out[ $key ] = urldecode( $parts[1] ?? '' );
			}
		}
		return $out;
	}

	/** Texto assinado: `id:<id em minúsculas>;request-id:<x-request-id>;ts:<ts>;`. */
	public static function manifest( string $data_id, string $request_id, string $ts ): string {
		return 'id:' . strtolower( $data_id ) . ';request-id:' . $request_id . ';ts:' . $ts . ';';
	}

	/** `x-signature: ts=<segundos>,v1=<hex>` → `[ts, v1]`. @return array{0:string,1:string} */
	public static function parse_signature( string $header ): array {
		$ts = '';
		$v1 = '';
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 'ts' === trim( $kv[0] ) ) {
				$ts = trim( $kv[1] );
			} elseif ( 'v1' === trim( $kv[0] ) ) {
				$v1 = strtolower( trim( $kv[1] ) );
			}
		}
		return array( $ts, $v1 );
	}

	public static function verify( string $secret, string $signature_header, string $request_id, string $data_id ): bool {
		if ( '' === $secret || '' === $request_id || '' === $data_id ) {
			return false;
		}
		list( $ts, $v1 ) = self::parse_signature( $signature_header );
		if ( '' === $ts || '' === $v1 || ! ctype_digit( $ts ) ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', self::manifest( $data_id, $request_id, $ts ), $secret );
		return hash_equals( $expected, $v1 );
	}

	private static function respond( int $status, string $message ): void {
		status_header( $status );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $message );
		exit;
	}
}
