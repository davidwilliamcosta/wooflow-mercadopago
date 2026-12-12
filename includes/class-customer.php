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

	/**
	 * Endereço de cobrança no formato do boleto (a Orders exige o bloco inteiro).
	 *
	 * @return array{address:array<string,string>,missing:array<int,string>}
	 */
	public static function boleto_address( WC_Order $order ): array {
		$meta = static function ( array $keys ) use ( $order ): string {
			foreach ( $keys as $key ) {
				$value = trim( (string) $order->get_meta( $key ) );
				if ( '' !== $value ) {
					return $value;
				}
			}
			return '';
		};
		return self::build_address(
			array(
				'zip'          => $order->get_billing_postcode(),
				'street'       => $order->get_billing_address_1(),
				'number'       => $meta( array( '_billing_number', 'billing_number' ) ),
				'neighborhood' => $meta( array( '_billing_neighborhood', 'billing_neighborhood' ) ),
				'city'         => $order->get_billing_city(),
				'state'        => $order->get_billing_state(),
			)
		);
	}

	/**
	 * Função pura: confere e normaliza os campos do endereço. Sem número vai
	 * "S/N" (regra da Orders); o que faltar volta em `missing`, com o nome que o
	 * cliente reconhece.
	 *
	 * @param array<string,mixed> $f `zip`, `street`, `number`, `neighborhood`, `city`, `state`.
	 * @return array{address:array<string,string>,missing:array<int,string>}
	 */
	public static function build_address( array $f ): array {
		$zip          = preg_replace( '/\D/', '', (string) ( $f['zip'] ?? '' ) );
		$street       = trim( (string) ( $f['street'] ?? '' ) );
		$number       = trim( (string) ( $f['number'] ?? '' ) );
		$neighborhood = trim( (string) ( $f['neighborhood'] ?? '' ) );
		$city         = trim( (string) ( $f['city'] ?? '' ) );
		$state        = strtoupper( trim( (string) ( $f['state'] ?? '' ) ) );

		$missing = array();
		if ( 8 !== strlen( $zip ) ) {
			$missing[] = __( 'CEP', 'wooflow-mercadopago' );
		}
		if ( '' === $street ) {
			$missing[] = __( 'endereço', 'wooflow-mercadopago' );
		}
		if ( '' === $neighborhood ) {
			$missing[] = __( 'bairro', 'wooflow-mercadopago' );
		}
		if ( '' === $city ) {
			$missing[] = __( 'cidade', 'wooflow-mercadopago' );
		}
		if ( ! preg_match( '/^[A-Z]{2}$/', $state ) ) {
			$missing[] = __( 'estado', 'wooflow-mercadopago' );
		}

		return array(
			'address' => array(
				'zip_code'      => $zip,
				'street_name'   => self::clip( $street, 100 ),
				'street_number' => '' === $number ? 'S/N' : self::clip( $number, 20 ),
				'neighborhood'  => self::clip( $neighborhood, 60 ),
				'city'          => self::clip( $city, 60 ),
				'state'         => $state,
			),
			'missing' => $missing,
		);
	}

	/** Normaliza CPF ou CNPJ: maiúsculas e sem pontuação/espaços (mantém letras do CNPJ alfanumérico). */
	public static function normalize_tax_id( string $raw ): string {
		return (string) preg_replace( '/[^0-9A-Z]/', '', strtoupper( $raw ) );
	}

	public static function tax_id_from_order( WC_Order $order ): string {
		foreach ( self::TAX_META_KEYS as $key ) {
			$doc = self::normalize_tax_id( (string) $order->get_meta( $key ) );
			if ( '' !== $doc ) {
				return $doc;
			}
		}
		return '';
	}

	public static function is_valid_tax_id( string $tax_id ): bool {
		if ( 11 === strlen( $tax_id ) ) {
			return self::is_valid_cpf( $tax_id );
		}
		if ( 14 === strlen( $tax_id ) ) {
			return self::is_valid_cnpj( $tax_id );
		}
		return false;
	}

	public static function clip( string $value, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}

	private static function is_valid_cpf( string $cpf ): bool {
		if ( ! preg_match( '/^\d{11}$/', $cpf ) || preg_match( '/^(\d)\1{10}$/', $cpf ) ) {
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
		if ( ! preg_match( '/^[0-9A-Z]{12}\d{2}$/', $cnpj ) || preg_match( '/^([0-9A-Z])\1{13}$/', $cnpj ) ) {
			return false;
		}
		$weights = array(
			array( 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 ),
			array( 6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2 ),
		);
		foreach ( $weights as $index => $weight ) {
			$sum = 0;
			foreach ( $weight as $i => $multiplier ) {
				$sum += ( ord( $cnpj[ $i ] ) - 48 ) * $multiplier;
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
