<?php
defined( 'ABSPATH' ) || exit;

/**
 * Recusa de cartão em português claro. Função pura: recebe o `status_detail`
 * que a Orders devolve e responde o que o comprador pode fazer.
 *
 * Nunca diz o motivo interno do antifraude (`cc_rejected_high_risk`): o texto
 * é o mesmo de uma recusa comum, para não ensinar a contornar a análise.
 */
class WFMP_Messages {

	/** Mensagem para o comprador. */
	public static function decline( string $detail ): string {
		$detail = strtolower( trim( $detail ) );

		switch ( $detail ) {
			case 'cc_rejected_insufficient_amount':
				return __( 'O cartão não tem limite suficiente. Use outro cartão ou outra forma de pagamento.', 'wooflow-mercadopago' );
			case 'cc_rejected_bad_filled_card_number':
				return __( 'Confira o número do cartão.', 'wooflow-mercadopago' );
			case 'cc_rejected_bad_filled_date':
				return __( 'Confira a validade do cartão.', 'wooflow-mercadopago' );
			case 'cc_rejected_bad_filled_security_code':
				return __( 'Confira o código de segurança do cartão.', 'wooflow-mercadopago' );
			case 'cc_rejected_bad_filled_other':
				return __( 'Confira os dados do cartão.', 'wooflow-mercadopago' );
			case 'cc_rejected_invalid_installments':
				return __( 'O cartão não aceita esse número de parcelas. Escolha outra quantidade.', 'wooflow-mercadopago' );
			case 'cc_rejected_call_for_authorize':
				return __( 'O banco pede que você autorize o pagamento. Ligue para ele ou use outro cartão.', 'wooflow-mercadopago' );
			case 'cc_rejected_card_disabled':
				return __( 'O cartão está desativado. Ative-o com o banco ou use outro.', 'wooflow-mercadopago' );
			case 'cc_rejected_duplicated_payment':
				return __( 'Você já fez um pagamento igual a este. Confira seus pedidos antes de tentar de novo.', 'wooflow-mercadopago' );
			case 'cc_rejected_max_attempts':
				return __( 'Você atingiu o limite de tentativas com este cartão. Use outro cartão ou tente mais tarde.', 'wooflow-mercadopago' );
			case 'cc_rejected_3ds_challenge':
			case 'cc_rejected_3ds_mandatory':
				return __( 'Não foi possível confirmar sua identidade com o banco. Tente de novo ou use outro cartão.', 'wooflow-mercadopago' );
			case 'cc_amount_rate_limit_exceeded':
				return __( 'Muitas tentativas em pouco tempo. Aguarde alguns minutos e tente de novo.', 'wooflow-mercadopago' );
			case 'cc_rejected_blacklist':
			case 'cc_rejected_high_risk':
			case 'cc_rejected_other_reason':
			case 'rejected_high_risk':
			default:
				return __( 'O pagamento não foi aprovado. Use outro cartão ou outra forma de pagamento.', 'wooflow-mercadopago' );
		}
	}

	/** Reembolso que o Mercado Pago pediu para repetir depois (limite de movimentos, instabilidade). */
	public static function refund_busy(): string {
		return __( 'O Mercado Pago pediu para aguardar alguns minutos antes de concluir o reembolso. Confira o pedido em instantes: se o reembolso já aparecer, não repita; senão, tente de novo.', 'wooflow-mercadopago' );
	}

	/**
	 * Falha ao gerar o boleto. Os pontos que mais derrubam a emissão são o CPF/CNPJ
	 * e o endereço de cobrança; o texto aponta para eles e oferece Pix ou cartão.
	 */
	public static function boleto_failure( bool $technical ): string {
		if ( $technical ) {
			return __( 'Não foi possível gerar o boleto agora. Tente novamente em instantes ou pague com Pix ou cartão.', 'wooflow-mercadopago' );
		}
		return __( 'O Mercado Pago não conseguiu gerar o boleto. Confira o CPF/CNPJ e o endereço de cobrança (CEP, rua, número, bairro, cidade e estado) ou pague com Pix ou cartão.', 'wooflow-mercadopago' );
	}

	/** Número de parcelas entre 1 e o máximo configurado (1 a 24). */
	public static function clamp_installments( $value, int $max ): int {
		$max = max( 1, min( 24, $max ) );
		return max( 1, min( $max, (int) $value ) );
	}
}
