<?php
defined( 'ABSPATH' ) || exit;

/**
 * Montagem do corpo de `POST /v1/orders`. Funções puras: recebem tipos simples
 * e devolvem o array, para o teste conferir sem WordPress.
 */
class WFMP_Payload {

	public const PIX_MIN_MINUTES = 30;
	public const PIX_MAX_MINUTES = 43200;

	/** Menor valor que a Orders aceita no boleto (medido: R$ 3,00 recusa, R$ 4,00 passa). */
	public const BOLETO_MIN_CENTS = 400;
	/** A doc diz 30 dias, mas a Orders recusou 29 e 30 (processing_error); a data ainda pula para o próximo dia útil. */
	public const BOLETO_MAX_DAYS = 25;

	/**
	 * @param array<string,mixed> $payer Veja `WFMP_Customer::payer_from_order()`.
	 * @return array<string,mixed>
	 */
	public static function pix( int $order_id, int $cents, array $payer, int $expires_minutes ): array {
		$amount  = WFMP_API::format_amount( $cents );
		$minutes = max( self::PIX_MIN_MINUTES, min( self::PIX_MAX_MINUTES, $expires_minutes ) );

		return array(
			'type'               => 'online',
			'processing_mode'    => 'automatic',
			'total_amount'       => $amount,
			'external_reference' => (string) $order_id,
			'payer'              => $payer,
			'transactions'       => array(
				'payments' => array(
					array(
						'amount'          => $amount,
						'expiration_time' => WFMP_API::iso_duration( $minutes ),
						'payment_method'  => array(
							'id'   => 'pix',
							'type' => 'bank_transfer',
						),
					),
				),
			),
		);
	}

	/**
	 * Boleto: comprador com CPF/CNPJ e endereço completo, vencimento em dias
	 * corridos (a Orders arredonda para o fim do dia e para o próximo dia útil).
	 *
	 * @param array<string,mixed>  $payer   Veja `WFMP_Customer::payer_from_order()`; precisa de `identification`.
	 * @param array<string,string> $address Veja `WFMP_Customer::build_address()`.
	 * @return array<string,mixed>
	 */
	public static function boleto( int $order_id, int $cents, array $payer, array $address, int $days ): array {
		$amount = WFMP_API::format_amount( $cents );
		$days   = max( 1, min( self::BOLETO_MAX_DAYS, $days ) );

		return array(
			'type'               => 'online',
			'processing_mode'    => 'automatic',
			'total_amount'       => $amount,
			'external_reference' => (string) $order_id,
			'payer'              => $payer + array( 'address' => $address ),
			'transactions'       => array(
				'payments' => array(
					array(
						'amount'          => $amount,
						'expiration_time' => 'P' . $days . 'D',
						'payment_method'  => array(
							'id'   => 'boleto',
							'type' => 'ticket',
						),
					),
				),
			),
		);
	}

	public const THREEDS_MODES = array( 'never', 'on_fraud_risk' );

	/**
	 * Cartão de crédito (ou débito) com o token gerado no navegador.
	 *
	 * O valor do pedido vai sem juros: o parcelamento com juros é regra da
	 * conta do Mercado Pago e o acréscimo é cobrado do comprador por ele.
	 *
	 * @param array<string,mixed> $payer Veja `WFMP_Customer::payer_from_order()`.
	 * @return array<string,mixed>
	 */
	public static function card( int $order_id, int $cents, array $payer, string $token, string $method_id, string $type, int $installments, string $three_ds = 'never' ): array {
		$amount = WFMP_API::format_amount( $cents );
		$type   = 'debit_card' === $type ? 'debit_card' : 'credit_card';

		$body = array(
			'type'               => 'online',
			'processing_mode'    => 'automatic',
			'total_amount'       => $amount,
			'external_reference' => (string) $order_id,
			'payer'              => $payer,
			'transactions'       => array(
				'payments' => array(
					array(
						'amount'         => $amount,
						'payment_method' => array(
							'id'           => $method_id,
							'type'         => $type,
							'token'        => $token,
							'installments' => 'debit_card' === $type ? 1 : max( 1, $installments ),
						),
					),
				),
			),
		);
		if ( 'on_fraud_risk' === $three_ds ) {
			$body['config'] = array(
				'online' => array(
					'transaction_security' => array(
						'validation'     => 'on_fraud_risk',
						'liability_shift' => 'required',
					),
				),
			);
		}
		return $body;
	}

	/**
	 * Corpo do reembolso parcial: pagamento e valor.
	 *
	 * @return array<string,mixed>
	 */
	public static function refund( string $payment_id, int $cents ): array {
		return array(
			'transactions' => array(
				array(
					'id'     => $payment_id,
					'amount' => WFMP_API::format_amount( $cents ),
				),
			),
		);
	}
}
