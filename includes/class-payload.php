<?php
defined( 'ABSPATH' ) || exit;

/**
 * Montagem do corpo de `POST /v1/orders`. Funções puras: recebem tipos simples
 * e devolvem o array, para o teste conferir sem WordPress.
 */
class WFMP_Payload {

	public const PIX_MIN_MINUTES = 30;
	public const PIX_MAX_MINUTES = 43200;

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
