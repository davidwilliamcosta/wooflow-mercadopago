/**
 * Checkout em blocos do WooCommerce: registra cartão, Pix e boleto.
 * O formulário do cartão é a mesma marcação do checkout clássico, montada
 * pelo núcleo `card-form.js`.
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settingsApi = window.wc && window.wc.wcSettings;
	var element = window.wp && window.wp.element;
	if ( ! registry || ! settingsApi || ! element || ! window.WFMPCard ) { return; }

	var h = element.createElement;
	var useEffect = element.useEffect;
	var useRef = element.useRef;
	var decode = ( window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities ) || function ( v ) { return v; };

	function Label( title ) {
		return function () { return h( 'span', null, decode( title ) ); };
	}

	function Plain( description ) {
		return function () {
			return description ? h( 'p', { className: 'wfmp-blocks__description' }, decode( description ) ) : null;
		};
	}

	function CardContent( data ) {
		var cfg = data.config || {};
		var card = new window.WFMPCard( cfg );

		return function ( props ) {
			var amount = parseInt( props.billing && props.billing.cartTotal && props.billing.cartTotal.value, 10 ) || 0;
			var responseTypes = props.emitResponse.responseTypes;
			var host = useRef( null );

			// Monta (e remonta quando o total muda) depois de a marcação estar na página.
			useEffect( function () {
				card.mount( amount );
				return function () { card.unmount(); };
			}, [ amount ] );

			// Antes de enviar o pedido: troca os dados do cartão pelo token.
			useEffect( function () {
				return props.eventRegistration.onPaymentSetup( function () {
					card.error( '' );
					return card.tokenize().then( function ( fields ) {
						return { type: responseTypes.SUCCESS, meta: { paymentMethodData: fields } };
					}, function ( err ) {
						var message = ( err && err.mpMessage ) || ( cfg.strings && cfg.strings.generic ) || 'Confira os dados do cartão.';
						card.error( message );
						return { type: responseTypes.ERROR, message: message };
					} );
				} );
			}, [ props.eventRegistration.onPaymentSetup ] );

			return h( 'div', null,
				data.description ? h( 'p', { className: 'wfmp-blocks__description' }, decode( data.description ) ) : null,
				h( 'div', { ref: host, dangerouslySetInnerHTML: { __html: data.markup } } )
			);
		};
	}

	[ 'dw_mercadopago', 'dw_mercadopago_pix', 'dw_mercadopago_boleto' ].forEach( function ( name ) {
		var data = settingsApi.getSetting( name + '_data', null );
		if ( ! data ) { return; }

		var content = data.card ? CardContent( data ) : Plain( data.description );
		registry.registerPaymentMethod( {
			name: name,
			label: h( Label( data.title ) ),
			ariaLabel: decode( data.title ),
			content: h( content ),
			edit: h( content ),
			canMakePayment: function () { return true; },
			supports: { features: data.supports || [ 'products' ] }
		} );
	} );
}() );
