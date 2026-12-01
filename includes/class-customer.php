<?php
defined( 'ABSPATH' ) || exit;

/**
 * Dados do comprador para a Orders: e-mail, nome e CPF/CNPJ quando válidos.
 *
 * Pix não exige documento; boleto e cartão exigem (Fases 3 e 4 validam no
 * checkout). Aqui o documento só entra no payload se passar na conferência dos
 * dígitos: documento inválido faz a Orders recusar o pedido inteiro.
 */
class WFMP_Customer {

	/** Metas onde os plugins de CPF/CNPJ brasileiros guardam o documento. */
	private const TAX_META_KEYS = array(
		'_billing_cpf',
		'_billing_cnpj',
		'billing_cpf',
		'billing_cnpj',
		'_billing_cpf_cnpj',
		'billing_cpf_cnpj',
		'_billing_document',
		'billing_document',
	);

	/**
	 * @return array{email:string,first_name?:string,last_name?:string,identification?:array{type:string,number:string}}
	 */
	public static function payer_from_order( WC_Order $order ): array {
		$payer = array( 'email' => (string) $order->get_billing_email() );

		$first = trim( (string) $order->get_billing_first_name() );
		$last  = trim( (string) $order->get_billing_last_name() );
		if ( '' !== $first ) {
			$payer['first_name'] = self::clip( $first, 80 );
		}
		if ( '' !== $last ) {
			$payer['last_name'] = self::clip( $last, 80 );
		}

		$tax = self::tax_id_from_order( $order );
		if ( self::is_valid_tax_id( $tax ) ) {
			$payer['identification'] = array(
				'type'   => 11 === strlen( $tax ) ? 'CPF' : 'CNPJ',
				'number' => $tax,
			);
		}
		return $payer;
	}

	public static function tax_id_from_order( WC_Order $order ): string {
		foreach ( self::TAX_META_KEYS as $key ) {
			$digits = preg_replace( '/\D/', '', (string) $order->get_meta( $key ) );
			if ( '' !== $digits ) {
				return $digits;
			}
		}
		return '';
	}

	public static function is_valid_tax_id( string $digits ): bool {
		if ( 11 === strlen( $digits ) ) {
			return self::is_valid_cpf( $digits );
		}
		if ( 14 === strlen( $digits ) ) {
			return self::is_valid_cnpj( $digits );
		}
		return false;
	}

	public static function clip( string $value, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}

	private static function is_valid_cpf( string $cpf ): bool {
		if ( preg_match( '/^(\d)\1{10}$/', $cpf ) ) {
			return false;
		}
		for ( $t = 9; $t < 11; $t++ ) {
			$sum = 0;
			for ( $i = 0; $i < $t; $i++ ) {
				$sum += (int) $cpf[ $i ] * ( ( $t + 1 ) - $i );
			}
			if ( (int) $cpf[ $t ] !== ( ( 10 * $sum ) % 11 ) % 10 ) {
				return false;
			}
		}
		return true;
	}

	private static function is_valid_cnpj( string $cnpj ): bool {
		if ( preg_match( '/^(\d)\1{13}$/', $cnpj ) ) {
			return false;
		}
		$weights = array(
			array( 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 ),
			array( 6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 ),
		);
		foreach ( $weights as $index => $weight ) {
			$sum = 0;
			foreach ( $weight as $i => $multiplier ) {
				$sum += (int) $cnpj[ $i ] * $multiplier;
			}
			$rest  = $sum % 11;
			$digit = $rest < 2 ? 0 : 11 - $rest;
			if ( (int) $cnpj[ 12 + $index ] !== $digit ) {
				return false;
			}
		}
		return true;
	}
}
