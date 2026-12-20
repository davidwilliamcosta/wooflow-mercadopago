<?php
defined( 'ABSPATH' ) || exit;

/**
 * Aplica no pedido do WooCommerce o que a Orders diz. Único lugar que muda o
 * status do pedido: webhook, cron, polling e o botão "Consultar" passam por aqui.
 *
 * Sempre recebe o pedido que a API acabou de devolver (reconsulta), nunca o
 * corpo cru do webhook. Idempotente: aplicar duas vezes o mesmo estado não
 * repete nota nem transição.
 */
class WFMP_Sync {

	public const META_ORDER_ID    = '_mercadopago_order_id';
	public const META_PAYMENT_ID  = '_mercadopago_payment_id';
	public const META_STATUS      = '_mercadopago_status';
	public const META_METHOD      = '_mercadopago_method';
	public const META_REFUNDED    = '_mercadopago_refunded_cents';
	public const META_CHARGEBACK  = '_mercadopago_chargeback';
	public const META_PIX_EXPIRES = '_mercadopago_pix_expires';
	public const META_BOLETO_URL  = '_mercadopago_boleto_url';
	public const META_BOLETO_LINE        = '_mercadopago_boleto_line';
	public const META_BOLETO_DUE         = '_mercadopago_boleto_due';
	public const META_PAID_AFTER_CANCEL  = '_mercadopago_paid_after_cancel';

	/** @var array<int,bool> Trava em memória para os testes puros (sem WordPress/MySQL). */
	private static array $memory_locks = array();

	/** @var array<int,bool> Pedidos que o próprio `apply()` está atualizando (evita reentrada no gancho de cancelamento). */
	private static array $syncing = array();

	public static function register(): void {
		add_action( 'woocommerce_order_status_cancelled', array( self::class, 'on_order_cancelled' ), 10, 2 );
	}

	public static function is_ours( WC_Order $order ): bool {
		return 0 === strpos( (string) $order->get_payment_method(), 'dw_mercadopago' );
	}

	/**
	 * Confere se o pedido da Orders pertence a este pedido do WooCommerce.
	 *
	 * Quando já há `META_ORDER_ID` guardado, exige que o id recebido (se
	 * presente) bata com o guardado e que a referência seja igual ao número do
	 * pedido em texto (ou vazia quando o id bate). Sem id guardado (adoção),
	 * exige também `total_amount` igual ao total do pedido em centavos e o meio
	 * do primeiro pagamento compatível com o gateway do pedido.
	 *
	 * @param array<string,mixed> $mp
	 */
	public static function belongs_to( WC_Order $order, array $mp ): bool {
		return '' === self::ownership_error( $order, $mp );
	}

	/**
	 * Motivo pelo qual a cobrança não pertence ao pedido (`referência`, `valor`,
	 * `meio` ou `id`), ou string vazia quando pertence.
	 *
	 * @param array<string,mixed> $mp
	 */
	private static function ownership_error( WC_Order $order, array $mp ): string {
		$order_id  = (string) $order->get_id();
		$reference = (string) ( $mp['external_reference'] ?? '' );
		$mp_id     = (string) ( $mp['id'] ?? '' );
		$stored    = (string) $order->get_meta( self::META_ORDER_ID );

		if ( '' !== $stored ) {
			if ( '' !== $mp_id && 0 !== strcasecmp( $stored, $mp_id ) ) {
				return 'id';
			}
			if ( '' === $reference ) {
				return '' !== $mp_id ? '' : 'referência';
			}
			return $reference === $order_id ? '' : 'referência';
		}

		if ( '' === $reference || $reference !== $order_id ) {
			return 'referência';
		}

		if ( ! isset( $mp['total_amount'] ) || ! is_numeric( $mp['total_amount'] ) ) {
			return 'valor';
		}
		if ( WFMP_API::to_cents( $mp['total_amount'] ) !== WFMP_API::to_cents( $order->get_total() ) ) {
			return 'valor';
		}

		if ( ! self::method_matches( (string) $order->get_payment_method(), WFMP_Status::first_payment( $mp ) ) ) {
			return 'meio';
		}

		return '';
	}

	/** @param array<string,mixed> $payment */
	private static function method_matches( string $gateway_id, array $payment ): bool {
		$method = $payment['payment_method'] ?? array();
		if ( ! is_array( $method ) ) {
			return false;
		}
		$id   = strtolower( (string) ( $method['id'] ?? '' ) );
		$type = strtolower( (string) ( $method['type'] ?? '' ) );

		switch ( $gateway_id ) {
			case 'dw_mercadopago':
				return in_array( $type, array( 'credit_card', 'debit_card' ), true );
			case 'dw_mercadopago_pix':
				return 'pix' === $id;
			case 'dw_mercadopago_boleto':
				return 'boleto' === $id;
		}
		return false;
	}

	/**
	 * Trava por pedido: usa `GET_LOCK` do MySQL e cai para `add_option` atômico
	 * (com prazo de 30 s) se o banco não suportar `GET_LOCK`.
	 *
	 * @return string|null Token da trava, ou null se o pedido seguiu ocupado.
	 */
	public static function acquire_lock( int $order_id, int $timeout = 5 ): ?string {
		global $wpdb;

		$key = 'wfmp_sync_' . $order_id;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
			$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( '1' === (string) $got ) {
				return 'mysql';
			}
			if ( '0' === (string) $got ) {
				return null;
			}
		}

		if ( function_exists( 'add_option' ) ) {
			$option   = '_wfmp_lock_' . $order_id;
			$deadline = microtime( true ) + max( 0, $timeout );
			do {
				$now   = time();
				$token = ( $now + 30 ) . ':' . uniqid( '', true );
				if ( add_option( $option, $token, '', 'no' ) ) {
					return 'option:' . $token;
				}
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $option, 'options' );
				}
				$current = (string) get_option( $option, '' );
				$expires = '' !== $current ? (int) strtok( $current, ':' ) : 0;
				if ( $expires > 0 && $expires < $now && function_exists( 'delete_option' ) ) {
					delete_option( $option );
					continue;
				}
				if ( microtime( true ) >= $deadline ) {
					return null;
				}
				usleep( 100000 );
			} while ( true );
		}

		if ( ! empty( self::$memory_locks[ $order_id ] ) ) {
			return null;
		}
		self::$memory_locks[ $order_id ] = true;
		return 'memory';
	}

	public static function release_lock( int $order_id, string $lock ): void {
		global $wpdb;

		if ( 'mysql' === $lock ) {
			if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_var' ) && method_exists( $wpdb, 'prepare' ) ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'wfmp_sync_' . $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			return;
		}

		if ( 0 === strpos( $lock, 'option:' ) && function_exists( 'delete_option' ) ) {
			$option = '_wfmp_lock_' . $order_id;
			$token  = substr( $lock, 7 );
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option, 'options' );
			}
			if ( (string) get_option( $option, '' ) === $token ) {
				delete_option( $option );
			}
			return;
		}

		if ( 'memory' === $lock ) {
			unset( self::$memory_locks[ $order_id ] );
		}
	}

	private const ATTEMPT_META = array(
		self::META_ORDER_ID,
		self::META_PAYMENT_ID,
		self::META_STATUS,
		self::META_PAID_AFTER_CANCEL,
		'_mercadopago_3ds_url',
		'_mercadopago_pix_qr_code',
		'_mercadopago_pix_qr_base64',
		'_mercadopago_pix_ticket_url',
		self::META_PIX_EXPIRES,
		self::META_BOLETO_URL,
		self::META_BOLETO_LINE,
		self::META_BOLETO_DUE,
		'_mercadopago_underpaid',
	);

	/**
	 * Limpa os restos da tentativa anterior no pedido (mantém `META_REFUNDED` e
	 * `META_CHARGEBACK`, que são histórico) e desagenda a expiração pendente.
	 */
	public static function forget_attempt( WC_Order $order ): void {
		foreach ( self::ATTEMPT_META as $meta ) {
			$order->delete_meta_data( $meta );
		}
		WFMP_Pix_Expiry::unschedule( $order->get_id() );
	}

	/**
	 * Uma nova tentativa criou outro pedido na Orders: o vínculo da tentativa anterior (recusada, cancelada)
	 * sai, senão o `apply()` ignora o pedido novo ("id difere do guardado") e o comprador fica sem Pix/boleto.
	 * A notificação tardia da tentativa antiga continua ignorada, pois o id guardado passa a ser o novo.
	 *
	 * @param array<string,mixed> $mp Resposta do `create_order`.
	 */
	public static function adopt( WC_Order $order, array $mp ): void {
		$mp_id  = (string) ( $mp['id'] ?? '' );
		$stored = (string) $order->get_meta( self::META_ORDER_ID );
		if ( '' === $mp_id || '' === $stored || 0 === strcasecmp( $stored, $mp_id ) ) {
			return;
		}
		self::forget_attempt( $order );
	}

	/**
	 * @param array<string,mixed> $mp     Pedido da Orders, recém-consultado.
	 * @param string              $source `webhook`, `cron`, `polling`, `manual` ou `checkout` (vai na nota).
	 * @return string Estado aplicado (`WFMP_Status::state()`), `skipped` ou `locked`.
	 */
	public static function apply( WC_Order $order, array $mp, string $source ): string {
		if ( ! self::is_ours( $order ) ) {
			return 'skipped';
		}

		$order_id = $order->get_id();
		$lock     = self::acquire_lock( $order_id );
		if ( null === $lock ) {
			WFMP_Logger::log( sprintf( 'Pedido %d: trava ocupada (%s); ignorado nesta tentativa.', $order_id, $source ), 'warning' );
			return 'locked';
		}

		self::$syncing[ $order_id ] = true;
		try {
			if ( function_exists( 'wc_get_order' ) ) {
				$fresh = wc_get_order( $order_id );
				if ( $fresh instanceof WC_Order ) {
					$order = $fresh;
				}
			}
			return self::apply_locked( $order, $mp, $source );
		} finally {
			unset( self::$syncing[ $order_id ] );
			self::release_lock( $order_id, $lock );
		}
	}

	/**
	 * Corpo do `apply()`, executado sempre dentro da trava por pedido.
	 *
	 * @param array<string,mixed> $mp
	 */
	private static function apply_locked( WC_Order $order, array $mp, string $source ): string {
		if ( ! self::is_ours( $order ) ) {
			return 'skipped';
		}

		// O pedido da Orders tem de ser o deste pedido do Woo: confere referência, id guardado e (na adoção) valor e meio.
		$mp_id    = (string) ( $mp['id'] ?? '' );
		$stored   = (string) $order->get_meta( self::META_ORDER_ID );
		$mismatch = self::ownership_error( $order, $mp );
		if ( '' !== $mismatch ) {
			WFMP_Logger::log(
				sprintf(
					'Pedido %d: cobrança %s ignorada (não pertence ao pedido: %s).',
					$order->get_id(),
					'' !== $mp_id ? $mp_id : 'sem id',
					$mismatch
				),
				'warning'
			);
			return 'skipped';
		}
		if ( '' === $stored && '' !== $mp_id ) {
			$order->update_meta_data( self::META_ORDER_ID, $mp_id );
		}

		$payment = WFMP_Status::first_payment( $mp );
		if ( ! empty( $payment['id'] ) && '' === (string) $order->get_meta( self::META_PAYMENT_ID ) ) {
			$order->update_meta_data( self::META_PAYMENT_ID, (string) $payment['id'] );
		}
		self::store_pix( $order, $payment );
		self::store_boleto( $order, $payment );

		$state       = WFMP_Status::state( $mp );
		$fingerprint = WFMP_Status::fingerprint( $mp );
		$changed     = $fingerprint !== (string) $order->get_meta( self::META_STATUS );

		switch ( $state ) {
			case 'paid':
				self::apply_paid( $order, $mp, $payment, $source );
				break;
			case 'pending':
				if ( $order->has_status( array( 'pending', 'failed' ) ) ) {
					$order->update_status( 'on-hold', __( 'Mercado Pago: aguardando o pagamento.', 'wooflow-mercadopago' ) );
				}
				break;
			case 'failed':
				if ( ! $order->is_paid() && ! $order->has_status( 'failed' ) ) {
					$order->update_status( 'failed', __( 'Mercado Pago: pagamento não aprovado.', 'wooflow-mercadopago' ) );
				}
				break;
			case 'cancelled':
				if ( ! $order->is_paid() && $order->has_status( array( 'pending', 'on-hold', 'failed' ) ) ) {
					$order->update_status( 'cancelled', __( 'Mercado Pago: pagamento cancelado ou expirado.', 'wooflow-mercadopago' ) );
				}
				break;
			case 'chargeback':
				if ( 'yes' !== (string) $order->get_meta( self::META_CHARGEBACK ) ) {
					$order->update_meta_data( self::META_CHARGEBACK, 'yes' );
					$order->add_order_note( __( 'Mercado Pago: o comprador contestou a cobrança (chargeback). O pedido não muda de status sozinho; confira o caso no painel do Mercado Pago.', 'wooflow-mercadopago' ) );
					WFMP_Logger::log( sprintf( 'Pedido %d: chargeback.', $order->get_id() ), 'warning' );
				}
				break;
		}

		if ( in_array( $state, array( 'failed', 'cancelled', 'refunded', 'chargeback' ), true ) ) {
			WFMP_Pix_Expiry::unschedule( $order->get_id() );
		}

		if ( in_array( $state, array( 'paid', 'refunded' ), true ) ) {
			self::sync_refunds( $order, WFMP_Status::refunded_cents( $mp ), WFMP_Status::latest_refund_id( $mp ) );
		}

		if ( $changed ) {
			$order->update_meta_data( self::META_STATUS, $fingerprint );
			WFMP_Logger::log( sprintf( 'Pedido %d: %s (%s) pela origem %s.', $order->get_id(), $fingerprint, $state, $source ) );
		}
		$order->save();
		return $state;
	}

	/** @param array<string,mixed> $mp @param array<string,mixed> $payment */
	private static function apply_paid( WC_Order $order, array $mp, array $payment, string $source ): void {
		if ( $order->is_paid() ) {
			return;
		}
		if ( 'yes' === (string) $order->get_meta( self::META_PAID_AFTER_CANCEL ) ) {
			return;
		}
		$expected = WFMP_API::to_cents( $order->get_total() );
		$paid     = WFMP_Status::paid_cents( $mp );

		if ( $order->has_status( 'cancelled' ) ) {
			$tx_id = (string) ( $payment['id'] ?? $mp['id'] ?? '' );
			if ( '' !== $tx_id ) {
				$order->set_transaction_id( $tx_id );
			}
			$shown_cents = $paid > 0 ? $paid : $expected;
			$order->update_meta_data( self::META_PAID_AFTER_CANCEL, 'yes' );
			$order->delete_meta_data( '_mercadopago_3ds_url' );
			$order->update_status( 'on-hold' );
			$order->add_order_note(
				sprintf(
					/* translators: %s: valor pago. */
					__( 'Mercado Pago: pagamento de %s aprovado para um pedido que estava cancelado. O pedido ficou em espera: confira o estoque e decida entre liberar o pedido ou reembolsar o comprador.', 'wooflow-mercadopago' ),
					wp_strip_all_tags( wc_price( $shown_cents / 100 ) )
				)
			);
			WFMP_Logger::log( sprintf( 'Pedido %d: pagamento de %d centavos aprovado após cancelamento; colocado em espera.', $order->get_id(), $shown_cents ), 'warning' );
			WFMP_Pix_Expiry::unschedule( $order->get_id() );
			return;
		}

		if ( $paid < $expected ) {
			// Pago a menor: não libera o pedido. O lojista decide (cobrar a diferença ou devolver).
			if ( ! $order->has_status( 'on-hold' ) ) {
				$order->update_status( 'on-hold' );
			}
			if ( 'yes' !== (string) $order->get_meta( '_mercadopago_underpaid' ) ) {
				$order->update_meta_data( '_mercadopago_underpaid', 'yes' );
				$order->add_order_note(
					sprintf(
						/* translators: 1: valor pago, 2: valor do pedido. */
						__( 'Mercado Pago: pagamento de %1$s menor que o total do pedido (%2$s). O pedido ficou em espera para você conferir.', 'wooflow-mercadopago' ),
						wp_strip_all_tags( wc_price( $paid / 100 ) ),
						wp_strip_all_tags( wc_price( $expected / 100 ) )
					)
				);
				WFMP_Logger::log( sprintf( 'Pedido %d: pago a menor (%d de %d centavos).', $order->get_id(), $paid, $expected ), 'warning' );
			}
			return;
		}

		$order->payment_complete( (string) ( $payment['id'] ?? $mp['id'] ?? '' ) );
		$order->add_order_note( __( 'Mercado Pago: pagamento confirmado.', 'wooflow-mercadopago' ) );
		$order->delete_meta_data( '_mercadopago_3ds_url' );
		WFMP_Pix_Expiry::unschedule( $order->get_id() );

		// Parcelamento com juros: o Mercado Pago cobra o acréscimo do comprador, e o pedido continua no valor da loja.
		if ( $paid > $expected ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: valor cobrado do comprador, 2: valor do pedido, 3: acréscimo. */
					__( 'Mercado Pago: o comprador pagou %1$s no parcelamento (pedido de %2$s, acréscimo de %3$s dos juros). O acréscimo não entra no total do pedido.', 'wooflow-mercadopago' ),
					wp_strip_all_tags( wc_price( $paid / 100 ) ),
					wp_strip_all_tags( wc_price( $expected / 100 ) ),
					wp_strip_all_tags( wc_price( ( $paid - $expected ) / 100 ) )
				)
			);
		}
	}

	/**
	 * Cria no Woo o reembolso que o Mercado Pago já fez. `refund_payment=false`:
	 * o dinheiro já voltou. Só o primeiro reembolso repõe o estoque (um
	 * reembolso parcial não diz quais itens voltaram).
	 */
	public static function sync_refunds( WC_Order $order, int $mp_refunded_cents, string $refund_id = '' ): void {
		$already = (int) $order->get_meta( self::META_REFUNDED );
		if ( $mp_refunded_cents <= $already ) {
			return;
		}
		$diff = $mp_refunded_cents - $already;

		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => $diff / 100,
				'reason'         => __( 'Reembolso feito no Mercado Pago.', 'wooflow-mercadopago' ),
				'refund_payment' => false,
				'restock_items'  => 0 === $already,
			)
		);
		if ( is_wp_error( $refund ) ) {
			WFMP_Logger::log( sprintf( 'Pedido %d: não consegui registrar o reembolso (%s).', $order->get_id(), $refund->get_error_message() ), 'error' );
			return;
		}
		$order->update_meta_data( self::META_REFUNDED, (string) $mp_refunded_cents );
		$formatted = wp_strip_all_tags( wc_price( $diff / 100 ) );
		$order->add_order_note(
			'' !== $refund_id
				? sprintf(
					/* translators: 1: id do reembolso no Mercado Pago, 2: valor reembolsado. */
					__( 'Mercado Pago: reembolso %1$s de %2$s confirmado.', 'wooflow-mercadopago' ),
					$refund_id,
					$formatted
				)
				: sprintf(
					/* translators: %s: valor reembolsado. */
					__( 'Mercado Pago: reembolso de %s feito.', 'wooflow-mercadopago' ),
					$formatted
				)
		);
		$order->save();
	}

	/** Guarda QR e prazo do Pix, que só a consulta devolve completos. @param array<string,mixed> $payment */
	private static function store_pix( WC_Order $order, array $payment ): void {
		$method = $payment['payment_method'] ?? array();
		if ( ! is_array( $method ) || 'pix' !== ( $method['id'] ?? '' ) ) {
			return;
		}
		foreach ( array(
			'_mercadopago_pix_qr_code'     => 'qr_code',
			'_mercadopago_pix_qr_base64'   => 'qr_code_base64',
			'_mercadopago_pix_ticket_url'  => 'ticket_url',
		) as $meta => $key ) {
			if ( ! empty( $method[ $key ] ) && '' === (string) $order->get_meta( $meta ) ) {
				$order->update_meta_data( $meta, (string) $method[ $key ] );
			}
		}
		if ( ! empty( $payment['date_of_expiration'] ) && '' === (string) $order->get_meta( self::META_PIX_EXPIRES ) ) {
			$ts = strtotime( (string) $payment['date_of_expiration'] );
			if ( $ts ) {
				$order->update_meta_data( self::META_PIX_EXPIRES, (string) $ts );
			}
		}
	}

	/** Guarda link, linha digitável e vencimento do boleto. @param array<string,mixed> $payment */
	private static function store_boleto( WC_Order $order, array $payment ): void {
		$method = $payment['payment_method'] ?? array();
		if ( ! is_array( $method ) || 'boleto' !== ( $method['id'] ?? '' ) ) {
			return;
		}
		foreach ( array(
			self::META_BOLETO_URL  => 'ticket_url',
			self::META_BOLETO_LINE => 'digitable_line',
		) as $meta => $key ) {
			if ( ! empty( $method[ $key ] ) && '' === (string) $order->get_meta( $meta ) ) {
				$order->update_meta_data( $meta, (string) $method[ $key ] );
			}
		}
		if ( ! empty( $payment['date_of_expiration'] ) && '' === (string) $order->get_meta( self::META_BOLETO_DUE ) ) {
			$ts = strtotime( (string) $payment['date_of_expiration'] );
			if ( $ts ) {
				$order->update_meta_data( self::META_BOLETO_DUE, (string) $ts );
			}
		}
	}

	/** Consulta a API e aplica. Devolve o estado, ou lança `WFMP_Exception` se a API falhar. */
	public static function refresh( WC_Order $order, string $source ): string {
		$mp_id = (string) $order->get_meta( self::META_ORDER_ID );
		if ( '' === $mp_id ) {
			return 'skipped';
		}
		$mp = WFMP_API::account()->get_order( $mp_id );
		return self::apply( $order, $mp, $source );
	}

	/**
	 * Ao cancelar um pedido deste plugin no WooCommerce, cancela também a
	 * cobrança ainda pendente na Orders (Pix ou boleto) para evitar pagamento
	 * depois do cancelamento. Falha na API não bloqueia o cancelamento.
	 *
	 * @param int           $order_id
	 * @param WC_Order|null $order
	 */
	public static function on_order_cancelled( $order_id, $order = null ): void {
		$id = (int) $order_id;
		if ( ! empty( self::$syncing[ $id ] ) ) {
			return;
		}
		if ( ! $order instanceof WC_Order ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
		}
		if ( ! $order instanceof WC_Order || ! self::is_ours( $order ) ) {
			return;
		}

		$mp_id = (string) $order->get_meta( self::META_ORDER_ID );
		if ( '' === $mp_id ) {
			WFMP_Pix_Expiry::unschedule( $order->get_id() );
			return;
		}

		try {
			$mp = WFMP_API::account()->get_order( $mp_id );
			if ( 'pending' === WFMP_Status::state( $mp ) ) {
				$cancelled = WFMP_API::account()->cancel_order( $mp_id, WFMP_API::idempotency_key( $order->get_id(), 'cancel' ) );
				$order->update_meta_data( self::META_STATUS, WFMP_Status::fingerprint( $cancelled ) );
				$order->add_order_note( __( 'Mercado Pago: cobrança pendente cancelada.', 'wooflow-mercadopago' ) );
				$order->save();
				WFMP_Logger::log( sprintf( 'Pedido %d: cobrança %s cancelada no Mercado Pago após cancelamento no WooCommerce.', $order->get_id(), $mp_id ) );
			}
		} catch ( WFMP_Exception $e ) {
			WFMP_Logger::log( sprintf( 'Pedido %d: não foi possível cancelar a cobrança %s no Mercado Pago: %s', $order->get_id(), $mp_id, $e->getMessage() ), 'warning' );
			$order->add_order_note( __( 'Mercado Pago: não foi possível cancelar a cobrança pendente automaticamente.', 'wooflow-mercadopago' ) );
		} finally {
			WFMP_Pix_Expiry::unschedule( $order->get_id() );
		}
	}
}
