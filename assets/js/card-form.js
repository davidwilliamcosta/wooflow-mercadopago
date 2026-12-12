/**
 * Formulário de cartão do Mercado Pago (núcleo compartilhado).
 *
 * Usado pelo checkout clássico (checkout.js), inclusive o do WooFlow Checkout.
 * Número, validade e CVV vivem em iframes do Mercado Pago (campos seguros);
 * aqui só se monta o formulário, se gera o token de uso único e se lê a
 * bandeira, o tipo e as parcelas. Nunca grava nem imprime dado de cartão.
 */
( function ( w ) {
	'use strict';

	var IDS = {
		form: 'wfmp-card-form',
		cardNumber: 'wfmp-cardNumber',
		expirationDate: 'wfmp-expirationDate',
		securityCode: 'wfmp-securityCode',
		cardholderName: 'wfmp-cardholderName',
		identificationType: 'wfmp-identificationType',
		identificationNumber: 'wfmp-identificationNumber',
		issuer: 'wfmp-issuer',
		installments: 'wfmp-installments'
	};

	function waitFor( test, ms ) {
		return new Promise( function ( resolve, reject ) {
			var start = Date.now();
			( function check() {
				if ( test() ) { return resolve(); }
				if ( Date.now() - start > ms ) { return reject( new Error( 'timeout' ) ); }
				setTimeout( check, 100 );
			}() );
		} );
	}

	/** Código de erro do SDK -> mensagem em português. */
	function friendly( cause, s ) {
		var code = String( ( cause && ( cause.code || cause.error ) ) || '' );
		var map = {
			'205': s.number, '208': s.expiry, '209': s.expiry, '212': s.document, '213': s.document, '214': s.document,
			'220': s.generic, '221': s.name, '224': s.cvv, 'E301': s.number, 'E302': s.cvv, '316': s.name, '322': s.document,
			'324': s.document, '325': s.expiry, '326': s.expiry, '106': s.generic, '109': s.generic
		};
		return map[ code ] || s.generic;
	}

	function messageFrom( err, s ) {
		if ( err && err.mpMessage ) { return err.mpMessage; }
		var list = Array.isArray( err ) ? err : ( err && Array.isArray( err.cause ) ? err.cause : [ err ] );
		var seen = [];
		list.forEach( function ( c ) {
			var m = friendly( c, s );
			if ( seen.indexOf( m ) === -1 ) { seen.push( m ); }
		} );
		return seen.join( ' ' );
	}

	/** CPF (11 dígitos) ou CNPJ (14 caracteres, numérico ou alfanumérico) do checkout, ou texto vazio. */
	var DOC_FIELDS = [ '#billing_cpf', '#billing_cnpj', '#billing_document', '#billing_cpf_cnpj', 'input[name="billing_cpf"]', 'input[name="billing_cnpj"]', 'input[name="billing_document"]' ];

	function checkoutDocument() {
		for ( var i = 0; i < DOC_FIELDS.length; i++ ) {
			var el = document.querySelector( DOC_FIELDS[ i ] );
			var raw = el && typeof el.value === 'string' ? el.value.toUpperCase().replace( /[^0-9A-Z]/g, '' ) : '';
			if ( /^\d{11}$/.test( raw ) || /^[0-9A-Z]{12}\d{2}$/.test( raw ) ) { return raw; }
		}
		return '';
	}

	function fire( el, type ) {
		el.dispatchEvent( new Event( type, { bubbles: true } ) );
	}

	function Card( cfg ) {
		this.cfg = cfg;
		this.s = cfg.strings || {};
		this.mp = null;
		this.form = null;
		this.methods = [];
		this.amount = 0;
		this.mounted = false;
		this.pending = null;
	}

	Card.prototype.status = function ( text ) {
		var el = document.querySelector( '[data-wfmp-status]' );
		if ( el ) { el.textContent = text || ''; el.hidden = ! text; }
	};

	Card.prototype.error = function ( text ) {
		var el = document.querySelector( '[data-wfmp-errors]' );
		if ( ! el ) { return; }
		el.textContent = text || '';
		el.hidden = ! text;
	};

	/** O formulário atual ainda está na página? (o WooCommerce pode trocar o HTML do pagamento) */
	Card.prototype.attached = function () {
		var host = document.getElementById( IDS.form );
		return !! ( this.mounted && host && host.getAttribute( 'data-wfmp-mounted' ) === '1' );
	};

	Card.prototype.mount = function ( amountCents ) {
		var self = this;
		// Montagem em andamento para o mesmo valor: o SDK recusa um segundo cardForm
		// ("already instantiated") e a primeira promessa nunca resolveria.
		if ( this.pending && this.amount === amountCents ) { return this.pending; }
		if ( this.pending ) {
			var again = function () { return self.mount( amountCents ); };
			return this.pending.then( again, again );
		}
		this.unmount();
		this.amount = amountCents;
		if ( ! amountCents || amountCents < 1 ) { return Promise.resolve(); }
		this.status( this.s.loading );

		this.pending = waitFor( function () { return w.MercadoPago; }, 15000 ).then( function () {
			if ( ! document.getElementById( IDS.form ) ) { return; }
			if ( ! self.mp ) { self.mp = new w.MercadoPago( self.cfg.publicKey, { locale: 'pt-BR' } ); }

			return new Promise( function ( resolve, reject ) {
				var timer = setTimeout( function () { reject( new Error( 'timeout' ) ); }, 20000 );
				self.form = self.mp.cardForm( {
					amount: ( amountCents / 100 ).toFixed( 2 ),
					iframe: true,
					form: {
						id: IDS.form,
						cardNumber: { id: IDS.cardNumber, placeholder: '0000 0000 0000 0000' },
						expirationDate: { id: IDS.expirationDate, placeholder: 'MM/AA', mode: 'short' },
						securityCode: { id: IDS.securityCode, placeholder: 'CVV' },
						cardholderName: { id: IDS.cardholderName },
						identificationType: { id: IDS.identificationType },
						identificationNumber: { id: IDS.identificationNumber },
						issuer: { id: IDS.issuer },
						installments: { id: IDS.installments }
					},
					callbacks: {
						onFormMounted: function ( err ) {
							clearTimeout( timer );
							if ( err ) { return reject( err ); }
							resolve();
						},
						onPaymentMethodsReceived: function ( err, methods ) {
							self.methods = err || ! methods ? [] : methods;
							self.showBrand( self.methods.length ? self.methods[ 0 ] : null );
						},
						onBinChange: function ( bin ) {
							if ( ! bin || bin.length < 6 ) { self.methods = []; self.showBrand( null ); }
						},
						onInstallmentsReceived: function ( err, data ) {
							if ( err ) { return; }
							self.capInstallments();
						},
						onError: function () { /* Os erros aparecem ao gerar o token. */ },
						onSubmit: function ( e ) { if ( e && e.preventDefault ) { e.preventDefault(); } }
					}
				} );
			} );
		} ).then( function () {
			var host = document.getElementById( IDS.form );
			if ( host ) { host.setAttribute( 'data-wfmp-mounted', '1' ); }
			self.mounted = true;
			self.status( '' );
			self.error( '' );
			self.bindDocument();
			return self.syncDocument();
		} ).catch( function () {
			self.status( '' );
			self.error( self.s.loadFail );
		} ).then( function () { self.pending = null; } );
		return this.pending;
	};

	/** Marca a bandeira detectada nas fichas e no texto abaixo do número. */
	Card.prototype.showBrand = function ( method ) {
		var id = method && method.id ? String( method.id ) : '';
		var name = method && method.name ? String( method.name ) : '';
		Array.prototype.forEach.call( document.querySelectorAll( '[data-wfmp-brand]' ), function ( chip ) {
			chip.classList.toggle( 'is-active', !! id && chip.getAttribute( 'data-wfmp-brand' ) === id );
		} );
		var label = document.querySelector( '[data-wfmp-brand-label]' );
		if ( label ) { label.textContent = ( this.s.brand || '' ) + ' ' + ( name || this.s.detect || '' ); }
	};

	/** O cliente pode trocar o documento sozinho: "o titular é outra pessoa?". */
	Card.prototype.bindDocument = function () {
		var self = this;
		var btn = document.querySelector( '[data-wfmp-doc-other]' );
		if ( ! btn || btn.getAttribute( 'data-wfmp-bound' ) === '1' ) { return; }
		btn.setAttribute( 'data-wfmp-bound', '1' );
		btn.addEventListener( 'click', function () {
			var row = document.querySelector( '[data-wfmp-doc]' );
			var note = document.querySelector( '[data-wfmp-doc-note]' );
			var input = document.getElementById( IDS.identificationNumber );
			if ( row ) { row.hidden = false; row.setAttribute( 'data-wfmp-manual', '1' ); }
			if ( note ) { note.hidden = true; }
			if ( input ) { input.value = ''; fire( input, 'input' ); input.focus(); }
			self.error( '' );
		} );
	};

	/** Mostra os campos do documento (faltou o do checkout ou o cliente pediu outro). */
	Card.prototype.revealDocument = function () {
		var row = document.querySelector( '[data-wfmp-doc]' );
		var note = document.querySelector( '[data-wfmp-doc-note]' );
		if ( row ) { row.hidden = false; }
		if ( note ) { note.hidden = true; }
	};

	/**
	 * Usa o CPF/CNPJ que o cliente já digitou no checkout e esconde os campos.
	 * Sem documento válido lá (ou sem o tipo na lista do Mercado Pago), os
	 * campos continuam à vista para ele preencher.
	 */
	Card.prototype.syncDocument = function () {
		var self = this;
		var row = document.querySelector( '[data-wfmp-doc]' );
		var note = document.querySelector( '[data-wfmp-doc-note]' );
		var select = document.getElementById( IDS.identificationType );
		var input = document.getElementById( IDS.identificationNumber );
		if ( ! row || ! select || ! input || row.getAttribute( 'data-wfmp-manual' ) === '1' ) { return Promise.resolve(); }

		var digits = checkoutDocument();
		if ( ! digits ) { self.revealDocument(); return Promise.resolve(); }

		var wanted = digits.length === 14 ? 'CNPJ' : 'CPF';
		return waitFor( function () { return select.options.length > 0; }, 4000 ).then( function () {
			var found = false;
			Array.prototype.forEach.call( select.options, function ( opt ) {
				if ( String( opt.value ).toUpperCase() === wanted || String( opt.text ).toUpperCase() === wanted ) {
					select.value = opt.value;
					found = true;
				}
			} );
			if ( ! found ) { return self.revealDocument(); }
			fire( select, 'change' );
			input.value = digits;
			fire( input, 'input' );
			fire( input, 'change' );
			row.hidden = true;
			if ( note ) { note.hidden = false; }
		}, function () { self.revealDocument(); } );
	};

	/** Corta as parcelas além do máximo configurado na loja. */
	Card.prototype.capInstallments = function () {
		var max = parseInt( this.cfg.maxInstallments, 10 ) || 12;
		var select = document.getElementById( IDS.installments );
		if ( ! select ) { return; }
		Array.prototype.slice.call( select.options ).forEach( function ( opt ) {
			var n = parseInt( opt.value, 10 );
			if ( n > max && opt.parentNode ) { opt.parentNode.removeChild( opt ); }
		} );
	};

	Card.prototype.unmount = function () {
		if ( this.form ) {
			try { this.form.unmount(); } catch ( e ) { /* já desmontado */ }
		}
		var host = document.getElementById( IDS.form );
		if ( host ) { host.removeAttribute( 'data-wfmp-mounted' ); }
		this.form = null;
		this.mounted = false;
		this.methods = [];
	};

	/** Gera o token e devolve os campos que o servidor espera. */
	Card.prototype.tokenize = function () {
		var self = this;
		if ( ! this.form || ! this.mounted ) {
			return Promise.reject( { mpMessage: this.s.loadFail } );
		}
		return this.syncDocument().then( function () {
			return self.form.createCardToken();
		} ).then( function ( res ) {
			var data = self.form.getCardFormData() || {};
			var token = ( res && res.token ) || data.token || '';
			var method = data.paymentMethodId || '';
			if ( ! token ) { throw { mpMessage: self.s.generic }; }
			if ( ! method ) { throw { mpMessage: self.s.method }; }
			var type = 'credit_card';
			self.methods.forEach( function ( m ) {
				if ( m.id === method && m.payment_type_id ) { type = m.payment_type_id; }
			} );
			var installments = parseInt( data.installments, 10 );
			if ( ! installments || installments < 1 ) { throw { mpMessage: self.s.choose }; }
			return {
				wfmp_token: token,
				wfmp_method_id: method,
				wfmp_type: type,
				wfmp_installments: String( installments ),
				wfmp_device: typeof w.MP_DEVICE_SESSION_ID === 'string' ? w.MP_DEVICE_SESSION_ID : ''
			};
		} ).catch( function ( err ) {
			var msg = messageFrom( err, self.s );
			if ( msg.indexOf( self.s.document ) !== -1 ) { self.revealDocument(); }
			throw { mpMessage: msg };
		} );
	};

	w.WFMPCard = Card;
}( window ) );
