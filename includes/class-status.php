<?php
defined( 'ABSPATH' ) || exit;

/**
 * Tradução do pedido da Orders para o que o WooCommerce entende.
 *
 * Só funções puras (recebem o array da API, devolvem valor): é o que o teste
 * `scripts/test-status.php` cobre sem WordPress.
 *
 * Estados devolvidos por `state()`:
 * - `paid`       processed/accredited ou partially_refunded
 * - `pending`    ainda esperando (Pix/boleto aguardando, processando, desafio)
 * - `failed`     failed
 * - `cancelled`  canceled ou expired
 * - `refunded`   refunded (reembolso total)
 * - `chargeback` charged_back
 * - `ignore`     não muda nada (waiting_retry, status desconhecido)
 */
class WFMP_Status {

	/** @param array<string,mixed> $mp Pedido da Orders. */
	public static function state( array $mp ): string {
		$status = strtolower( (string) ( $mp['status'] ?? '' ) );
		$detail = strtolower( (string) ( $mp['status_detail'] ?? '' ) );

		switch ( $status ) {
			case 'processed':
				return in_array( $detail, array( 'accredited', 'partially_refunded' ), true ) ? 'paid' : 'pending';
			case 'refunded':
				return 'refunded';
			case 'charged_back':
				return 'chargeback';
			case 'failed':
				return 'failed';
			case 'canceled':
			case 'cancelled':
			case 'expired':
				return 'cancelled';
			case 'action_required':
				return 'waiting_retry' === $detail ? 'ignore' : 'pending';
			case 'created':
			case 'processing':
			case 'in_process':
				return 'pending';
		}
		return 'ignore';
	}

	/** Valor já reembolsado, em centavos: lista `refunds[]` processados; sem ela, `refunded_amount` dos pagamentos. @param array<string,mixed> $mp */
	public static function refunded_cents( array $mp ): int {
		$refunds = $mp['transactions']['refunds'] ?? null;
		if ( is_array( $refunds ) && $refunds ) {
			$sum = 0;
			foreach ( $refunds as $refund ) {
				if ( is_array( $refund ) && 'processed' === strtolower( (string) ( $refund['status'] ?? '' ) ) ) {
					$sum += self::cents( $refund['amount'] ?? 0 );
				}
			}
			return $sum;
		}

		$sum = 0;
		foreach ( (array) ( $mp['transactions']['payments'] ?? array() ) as $payment ) {
			if ( is_array( $payment ) ) {
				$sum += self::cents( $payment['refunded_amount'] ?? 0 );
			}
		}
		return $sum;
	}

	/** Id do último reembolso processado em `transactions.refunds[]`, ou vazio. @param array<string,mixed> $mp */
	public static function latest_refund_id( array $mp ): string {
		$refunds = $mp['transactions']['refunds'] ?? null;
		if ( ! is_array( $refunds ) ) {
			return '';
		}
		$id = '';
		foreach ( $refunds as $refund ) {
			if ( is_array( $refund ) && 'processed' === strtolower( (string) ( $refund['status'] ?? '' ) ) && ! empty( $refund['id'] ) ) {
				$id = trim( (string) $refund['id'] );
			}
		}
		return $id;
	}

	/** Valor pago (bruto, antes de reembolso), em centavos. @param array<string,mixed> $mp */
	public static function paid_cents( array $mp ): int {
		if ( isset( $mp['total_paid_amount'] ) ) {
			return self::cents( $mp['total_paid_amount'] );
		}
		$sum = 0;
		foreach ( (array) ( $mp['transactions']['payments'] ?? array() ) as $payment ) {
			if ( is_array( $payment ) ) {
				$sum += self::cents( $payment['paid_amount'] ?? 0 );
			}
		}
		return $sum;
	}

	/** Primeiro pagamento do pedido (Pix e boleto têm um só). @param array<string,mixed> $mp @return array<string,mixed> */
	public static function first_payment( array $mp ): array {
		$payments = $mp['transactions']['payments'] ?? array();
		return is_array( $payments ) && isset( $payments[0] ) && is_array( $payments[0] ) ? $payments[0] : array();
	}

	/** Motivo detalhado do pedido, em minúsculas (`cc_rejected_*`, `accredited`…). @param array<string,mixed> $mp */
	public static function detail( array $mp ): string {
		$payment = self::first_payment( $mp );
		$detail  = (string) ( $payment['status_detail'] ?? '' );
		if ( '' === $detail || 'failed' === strtolower( $detail ) ) {
			$detail = (string) ( $mp['status_detail'] ?? $detail );
		}
		return strtolower( $detail );
	}

	/**
	 * Endereço do desafio 3DS que o comprador precisa abrir, ou vazio. Só
	 * aceita HTTPS (o iframe nunca carrega outra coisa).
	 *
	 * @param array<string,mixed> $mp
	 */
	public static function challenge_url( array $mp ): string {
		$payment = self::first_payment( $mp );
		$url     = $payment['payment_method']['transaction_security']['url'] ?? '';
		return is_string( $url ) && 0 === strpos( $url, 'https://' ) ? $url : '';
	}

	/** Chave guardada em meta para dizer "já apliquei este estado". @param array<string,mixed> $mp */
	public static function fingerprint( array $mp ): string {
		return strtolower( (string) ( $mp['status'] ?? '' ) ) . '/' . strtolower( (string) ( $mp['status_detail'] ?? '' ) );
	}

	/** @param mixed $amount */
	private static function cents( $amount ): int {
		return (int) round( (float) $amount * 100 );
	}
}
