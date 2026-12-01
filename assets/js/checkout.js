/**
 * Checkout clássico: monta o formulário do cartão, refaz quando o valor muda e
 * troca os dados do cartão pelo token antes de enviar o pedido.
 */
( function ( $, w ) {
	'use strict';

	var cfg = w.wfmpCard;
	if ( ! cfg || ! w.WFMPCard ) { return; }

	var card = new w.WFMPCard( cfg );
	var amount = parseInt( cfg.amount, 10 ) || 0;
	var fresh = false;
	var busy = false;

	function selected() {
		return $( 'input[name="payment_method"]:checked' ).val() === 'dw_mercadopago';
	}

	function ensure() {
		if ( ! document.getElementById( 'wfmp-card-form' ) ) { return; }
		if ( card.attached() && card.amount === amount ) { return; }
		card.mount( amount );
	}

	function fill( fields ) {
		Object.keys( fields ).forEach( function ( name ) {
			$( '[data-wfmp-card] input[name="' + name + '"]' ).val( fields[ name ] );
		} );
	}

	function clear() {
		fill( { wfmp_token: '', wfmp_method_id: '', wfmp_type: '', wfmp_installments: '', wfmp_device: '' } );
	}

	function scrollToError() {
		var el = document.querySelector( '[data-wfmp-errors]' );
		if ( el && el.scrollIntoView ) { el.scrollIntoView( { block: 'center', behavior: 'smooth' } ); }
	}

	// Cada envio gera um token novo: o anterior é de uso único e já foi gasto.
	function prepare( $form, resubmit ) {
		if ( busy ) { return; }
		busy = true;
		card.error( '' );
		$form.addClass( 'processing' ).block( { message: null, overlayCSS: { background: '#fff', opacity: 0.6 } } );
		card.tokenize().then( function ( fields ) {
			fill( fields );
			fresh = true;
			busy = false;
			$form.removeClass( 'processing' ).unblock();
			resubmit();
		}, function ( err ) {
			busy = false;
			clear();
			$form.removeClass( 'processing' ).unblock();
			card.error( ( err && err.mpMessage ) || cfg.strings.generic );
			scrollToError();
		} );
	}

	// Checkout: o WooCommerce chama este gancho no formulário, sem esperar promessa; devolve false e reenvia depois.
	$( 'form.checkout' ).on( 'checkout_place_order_dw_mercadopago', function () {
		if ( fresh ) {
			fresh = false;
			return true;
		}
		prepare( $( 'form.checkout' ), function () { $( 'form.checkout' ).trigger( 'submit' ); } );
		return false;
	} );

	// Tela "pagar pedido": o formulário envia direto, sem o gancho acima.
	$( document ).on( 'submit', 'form#order_review', function ( e ) {
		if ( ! selected() || fresh ) {
			fresh = false;
			return;
		}
		e.preventDefault();
		e.stopImmediatePropagation();
		var form = this;
		prepare( $( form ), function () { fresh = true; form.submit(); } );
	} );

	// O valor novo chega na resposta do WooCommerce (fragmento `wfmp-amount`).
	$( document.body ).on( 'updated_checkout', function ( e, data ) {
		var next = data && data.fragments && data.fragments[ 'wfmp-amount' ];
		if ( typeof next !== 'undefined' ) {
			amount = parseInt( next, 10 ) || amount;
		}
		ensure();
		syncDocument();
	} );

	// O cliente pode preencher o CPF/CNPJ do checkout depois de o formulário abrir.
	function syncDocument() { if ( card.attached() ) { card.syncDocument(); } }
	$( document ).on( 'change blur', '#billing_cpf, #billing_cnpj, #billing_document, #billing_cpf_cnpj', syncDocument );

	// A falha do pedido recarrega o formulário sem perder o que o cliente já digitou.
	$( document.body ).on( 'checkout_error', function () { clear(); fresh = false; } );

	$( document.body ).on( 'payment_method_selected', ensure );
	$( ensure );
}( jQuery, window ) );
