<?php
defined( 'ABSPATH' ) || exit;

/**
 * Pix (QR Code e "copia e cola", com contagem regressiva e consulta periódica) e
 * boleto (linha digitável, vencimento e link) na página de obrigado, na conta
 * do cliente e no e-mail do pedido.
 *
 * A consulta (`admin-ajax`, aberta a visitante) exige o `order_key` do pedido e
 * tem freio por pedido; ela só devolve "pago" ou "aguardando".
 */
class WFMP_Instructions {

	private const AJAX = 'wfmp_pix_status';

	public static function register(): void {
		add_action( 'woocommerce_thankyou_dw_mercadopago_pix', array( self::class, 'render_thankyou' ) );
		add_action( 'woocommerce_thankyou_dw_mercadopago_boleto', array( self::class, 'render_boleto_thankyou' ) );
		add_action( 'woocommerce_thankyou_dw_mercadopago', array( self::class, 'render_card_thankyou' ) );
		add_action( 'woocommerce_view_order', array( self::class, 'render_view_order' ), 5 );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'render_email' ), 10, 4 );
		add_action( 'wp_ajax_' . self::AJAX, array( self::class, 'ajax_status' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX, array( self::class, 'ajax_status' ) );
	}

	/** O pedido ainda tem Pix a pagar? */
	private static function waiting( WC_Order $order ): bool {
		return 'dw_mercadopago_pix' === $order->get_payment_method()
			&& $order->has_status( array( 'on-hold', 'pending' ) )
			&& 'yes' !== (string) $order->get_meta( WFMP_Sync::META_PAID_AFTER_CANCEL )
			&& '' !== (string) $order->get_meta( '_mercadopago_pix_qr_code' );
	}

	/** O pedido ainda tem boleto a pagar? */
	private static function waiting_boleto( WC_Order $order ): bool {
		return 'dw_mercadopago_boleto' === $order->get_payment_method()
			&& $order->has_status( array( 'on-hold', 'pending' ) )
			&& 'yes' !== (string) $order->get_meta( WFMP_Sync::META_PAID_AFTER_CANCEL )
			&& '' !== (string) $order->get_meta( WFMP_Sync::META_BOLETO_URL );
	}

	public static function render_boleto_thankyou( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order && self::waiting_boleto( $order ) ) {
			self::render_boleto( $order );
		}
	}

	private static function render_boleto( WC_Order $order ): void {
		$line = (string) $order->get_meta( WFMP_Sync::META_BOLETO_LINE );
		$url  = (string) $order->get_meta( WFMP_Sync::META_BOLETO_URL );
		$due  = (int) $order->get_meta( WFMP_Sync::META_BOLETO_DUE );
		$id   = 'wfmp-boleto-' . $order->get_id();

		self::styles();
		echo '<section class="wfmp-pix" id="' . esc_attr( $id ) . '">';
		echo '<h2 class="wfmp-pix__title">' . esc_html__( 'Pague com boleto', 'wooflow-mercadopago' ) . '</h2>';
		if ( $due > 0 ) {
			echo '<p>' . esc_html__( 'Vencimento:', 'wooflow-mercadopago' ) . ' <strong>' . esc_html( wp_date( 'd/m/Y', $due ) ) . '</strong></p>';
		}
		if ( '' !== $line ) {
			echo '<p>' . esc_html__( 'Linha digitável:', 'wooflow-mercadopago' ) . '</p>';
			echo '<textarea readonly rows="2" class="wfmp-pix__code" data-wfmp-code aria-label="' . esc_attr__( 'Linha digitável', 'wooflow-mercadopago' ) . '">' . esc_textarea( $line ) . '</textarea>';
		}
		echo '<div class="wfmp-pix__actions">';
		if ( '' !== $line ) {
			echo '<button type="button" class="wfmp-btn wfmp-btn--primary" data-wfmp-copy>' . self::icon( 'copy' ) . '<span>' . esc_html__( 'Copiar linha digitável', 'wooflow-mercadopago' ) . '</span></button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG e CSS fixos do plugin, sem dado de usuário.
		}
		if ( 0 === strpos( $url, 'https://' ) ) {
			echo '<a class="wfmp-btn wfmp-btn--secondary" href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . self::icon( 'printer' ) . '<span>' . esc_html__( 'Abrir e imprimir o boleto', 'wooflow-mercadopago' ) . '</span></a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG e CSS fixos do plugin, sem dado de usuário.
		}
		echo '</div>';
		if ( '' !== $line ) {
			echo '<p class="wfmp-pix__copied" data-wfmp-copied role="status" hidden>' . esc_html__( 'Linha digitável copiada!', 'wooflow-mercadopago' ) . '</p>';
		}
		echo '<p data-wfmp-status>' . esc_html__( 'O pagamento é confirmado em até 2 dias úteis depois de pago.', 'wooflow-mercadopago' ) . '</p>';
		echo '</section>';

		$config = array(
			'root'    => '#' . $id,
			'expires' => 0,
			'poll'    => false,
		);
		wp_print_inline_script_tag( 'window.wfmpPix=' . wp_json_encode( $config ) . ';' . self::script() );
	}

	public static function render_thankyou( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order && self::waiting( $order ) ) {
			self::render( $order, true );
		}
	}

	public static function render_view_order( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		if ( self::waiting( $order ) ) {
			self::render( $order, false );
		} elseif ( self::waiting_boleto( $order ) ) {
			self::render_boleto( $order );
		}
	}

	/**
	 * Cartão na página de obrigado: confirmação em andamento e, quando o banco
	 * pede, o desafio 3DS dentro de um iframe do próprio Mercado Pago.
	 */
	public static function render_card_thankyou( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || 'dw_mercadopago' !== $order->get_payment_method() || ! $order->has_status( array( 'on-hold', 'pending' ) ) ) {
			return;
		}
		$url = (string) $order->get_meta( '_mercadopago_3ds_url' );
		$id  = 'wfmp-card-wait-' . $order->get_id();

		self::styles();
		echo '<section class="wfmp-pix" id="' . esc_attr( $id ) . '">';
		echo '<h2 class="wfmp-pix__title">' . esc_html( '' !== $url ? __( 'Confirme o pagamento com seu banco', 'wooflow-mercadopago' ) : __( 'Confirmando o pagamento', 'wooflow-mercadopago' ) ) . '</h2>';
		if ( '' !== $url && 0 === strpos( $url, 'https://' ) ) {
			echo '<iframe title="' . esc_attr__( 'Confirmação do banco', 'wooflow-mercadopago' ) . '" src="' . esc_url( $url ) . '" style="width:100%;height:520px;border:0" referrerpolicy="origin" allow="payment"></iframe>';
		}
		echo '<p data-wfmp-status>' . esc_html__( 'Aguardando a confirmação. Esta página atualiza sozinha quando o pagamento for aprovado.', 'wooflow-mercadopago' ) . '</p>';
		echo '<p data-wfmp-retry hidden><a class="button" href="' . esc_url( $order->get_checkout_payment_url() ) . '">' . esc_html__( 'Tentar pagar de novo', 'wooflow-mercadopago' ) . '</a></p>';
		echo '</section>';

		$config = array(
			'root'    => '#' . $id,
			'expires' => 0,
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'action'  => self::AJAX,
			'order'   => $order->get_id(),
			'key'     => $order->get_order_key(),
			'poll'    => true,
			'paid'    => __( 'Pagamento confirmado! Obrigado.', 'wooflow-mercadopago' ),
			'expired' => '',
		);
		wp_print_inline_script_tag( 'window.wfmpPix=' . wp_json_encode( $config ) . ';' . self::script() );
	}

	/** @param mixed $order */
	public static function render_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}
		if ( self::waiting_boleto( $order ) ) {
			self::render_boleto_email( $order, (bool) $plain_text );
			return;
		}
		if ( ! self::waiting( $order ) ) {
			return;
		}
		$code = (string) $order->get_meta( '_mercadopago_pix_qr_code' );
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Pix copia e cola:', 'wooflow-mercadopago' ) . "\n" . esc_html( $code ) . "\n\n";
			return;
		}
		echo '<h2>' . esc_html__( 'Pague com Pix', 'wooflow-mercadopago' ) . '</h2>';
		echo '<p>' . esc_html__( 'Pix copia e cola:', 'wooflow-mercadopago' ) . '</p>';
		echo '<p style="word-break:break-all;font-family:monospace;">' . esc_html( $code ) . '</p>';
		$url = (string) $order->get_meta( '_mercadopago_pix_ticket_url' );
		if ( '' !== $url ) {
			echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Abrir o QR Code', 'wooflow-mercadopago' ) . '</a></p>';
		}
	}

	private static function render_boleto_email( WC_Order $order, bool $plain_text ): void {
		$line = (string) $order->get_meta( WFMP_Sync::META_BOLETO_LINE );
		$url  = (string) $order->get_meta( WFMP_Sync::META_BOLETO_URL );
		$due  = (int) $order->get_meta( WFMP_Sync::META_BOLETO_DUE );
		$when = $due > 0 ? wp_date( 'd/m/Y', $due ) : '';

		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Boleto', 'wooflow-mercadopago' ) . ( '' !== $when ? ' (' . esc_html( $when ) . ')' : '' ) . "\n";
			if ( '' !== $line ) {
				echo esc_html( $line ) . "\n";
			}
			echo esc_url_raw( $url ) . "\n\n";
			return;
		}
		echo '<h2>' . esc_html__( 'Pague com boleto', 'wooflow-mercadopago' ) . '</h2>';
		if ( '' !== $when ) {
			echo '<p>' . esc_html__( 'Vencimento:', 'wooflow-mercadopago' ) . ' <strong>' . esc_html( $when ) . '</strong></p>';
		}
		if ( '' !== $line ) {
			echo '<p style="word-break:break-all;font-family:monospace;">' . esc_html( $line ) . '</p>';
		}
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Abrir o boleto', 'wooflow-mercadopago' ) . '</a></p>';
	}

	private static function render( WC_Order $order, bool $poll ): void {
		$code    = (string) $order->get_meta( '_mercadopago_pix_qr_code' );
		$qr      = preg_replace( '/[^A-Za-z0-9+\/=]/', '', (string) $order->get_meta( '_mercadopago_pix_qr_base64' ) );
		$expires = (int) $order->get_meta( WFMP_Sync::META_PIX_EXPIRES );
		$id      = 'wfmp-pix-' . $order->get_id();

		self::styles();
		echo '<section class="wfmp-pix" id="' . esc_attr( $id ) . '">';
		echo '<h2 class="wfmp-pix__title">' . esc_html__( 'Pague com Pix', 'wooflow-mercadopago' ) . '</h2>';
		if ( '' !== $qr ) {
			echo '<p class="wfmp-pix__qr"><img alt="' . esc_attr__( 'QR Code do Pix', 'wooflow-mercadopago' ) . '" src="data:image/png;base64,' . esc_attr( $qr ) . '"></p>';
		}
		echo '<p>' . esc_html__( 'Ou copie o código e cole no app do seu banco (Pix copia e cola):', 'wooflow-mercadopago' ) . '</p>';
		echo '<textarea readonly rows="4" class="wfmp-pix__code" data-wfmp-code aria-label="' . esc_attr__( 'Código Pix copia e cola', 'wooflow-mercadopago' ) . '">' . esc_textarea( $code ) . '</textarea>';
		echo '<div class="wfmp-pix__actions"><button type="button" class="wfmp-btn wfmp-btn--primary" data-wfmp-copy>' . self::icon( 'copy' ) . '<span>' . esc_html__( 'Copiar código Pix', 'wooflow-mercadopago' ) . '</span></button></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG e CSS fixos do plugin, sem dado de usuário.
		echo '<p class="wfmp-pix__copied" data-wfmp-copied role="status" hidden>' . esc_html__( 'Código copiado!', 'wooflow-mercadopago' ) . '</p>';
		if ( $expires > 0 ) {
			echo '<p data-wfmp-timer hidden>' . esc_html__( 'Este Pix vence em', 'wooflow-mercadopago' ) . ' <strong data-wfmp-left></strong></p>';
		}
		echo '<p data-wfmp-status>' . esc_html__( 'Aguardando o pagamento. Esta página atualiza sozinha quando o Pix for confirmado.', 'wooflow-mercadopago' ) . '</p>';
		echo '</section>';

		$config = array(
			'root'    => '#' . $id,
			'expires' => $expires,
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'action'  => self::AJAX,
			'order'   => $order->get_id(),
			'key'     => $order->get_order_key(),
			'poll'    => $poll,
			'paid'    => __( 'Pagamento confirmado! Obrigado.', 'wooflow-mercadopago' ),
			'expired' => __( 'O prazo deste Pix terminou. Faça um novo pedido.', 'wooflow-mercadopago' ),
		);
		wp_print_inline_script_tag( 'window.wfmpPix=' . wp_json_encode( $config ) . ';' . self::script() );
	}

	/** Ícones Lucide embutidos (copy, printer), sem requisição extra. */
	private static function icon( string $name ): string {
		$paths = array(
			'copy'    => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
			'printer' => '<path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6"/><rect x="6" y="14" width="12" height="8" rx="1"/>',
		);
		return '<svg class="wfmp-btn__icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
	}

	/** Visual das caixas da página de obrigado, impresso uma vez. Cores e raio vêm do WooFlow Checkout, com reserva. */
	private static function styles(): void {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		echo '<style id="wfmp-instructions-css">' . self::css() . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG e CSS fixos do plugin, sem dado de usuário.
	}

	private static function css(): string {
		return <<<'CSS'
.wfmp-pix{--wfmp-p:var(--wooflow-btn-primary-bg,#2563eb);--wfmp-pt:var(--wooflow-btn-primary-text,#fff);--wfmp-ph:var(--wooflow-btn-primary-bg-hover,#1d4ed8);--wfmp-r:var(--wooflow-btn-radius,10px);--wfmp-b:var(--wooflow-border,#e5e7eb);--wfmp-m:var(--wooflow-muted,#6b7280);margin:0 0 2em;padding:1.5em;border:1px solid var(--wfmp-b);border-radius:calc(var(--wfmp-r) + 4px);background:var(--wooflow-card-bg,#fff);max-width:100%;box-sizing:border-box}
.wfmp-pix .wfmp-pix__title{margin:0 0 .75em;text-align:center;font-size:1.35em}
.wfmp-pix .wfmp-pix__qr{margin:0 0 1em;text-align:center}
.wfmp-pix .wfmp-pix__qr img{max-width:240px;width:100%;height:auto}
.wfmp-pix textarea.wfmp-pix__code{display:block;width:100%;min-height:auto!important;height:auto;box-sizing:border-box;padding:12px 14px;border:1px solid var(--wfmp-b);border-radius:var(--wfmp-r);background:#f9fafb;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,monospace;word-break:break-all;resize:vertical}
.wfmp-pix .wfmp-pix__actions{display:flex;flex-wrap:wrap;gap:12px;margin:14px 0 0}
.wfmp-pix .wfmp-btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;flex:1 1 200px;min-height:46px;margin:0;padding:10px 18px;border:1px solid var(--wfmp-p);border-radius:var(--wfmp-r);font-size:15px;font-weight:600;line-height:1.2;text-decoration:none;text-transform:none;letter-spacing:0;cursor:pointer;box-shadow:none;transition:background-color .15s,border-color .15s,color .15s}
.wfmp-pix .wfmp-btn.wfmp-btn--primary{background:var(--wfmp-p);color:var(--wfmp-pt)}
.wfmp-pix .wfmp-btn.wfmp-btn--primary:hover,.wfmp-pix .wfmp-btn.wfmp-btn--primary:focus{background:var(--wfmp-ph);border-color:var(--wfmp-ph);color:var(--wooflow-btn-primary-text-hover,#fff)}
.wfmp-pix .wfmp-btn.wfmp-btn--secondary{background:transparent;color:var(--wfmp-p)}
.wfmp-pix .wfmp-btn.wfmp-btn--secondary:hover,.wfmp-pix .wfmp-btn.wfmp-btn--secondary:focus{background:var(--wfmp-p);color:var(--wfmp-pt)}
.wfmp-pix .wfmp-btn:focus-visible{outline:2px solid var(--wfmp-p);outline-offset:2px}
.wfmp-pix .wfmp-btn__icon{flex:0 0 auto}
.wfmp-pix .wfmp-pix__copied{margin:10px 0 0;text-align:center;font-size:14px;font-weight:600;color:#15803d}
.wfmp-pix [data-wfmp-timer]{margin:14px 0 0;text-align:center;font-size:15px}
.wfmp-pix [data-wfmp-status]{margin:16px 0 0;text-align:center;color:var(--wfmp-m);font-size:14px}
CSS;
	}

	private static function script(): string {
		return <<<'JS'
(function(){var c=window.wfmpPix;if(!c)return;var r=document.querySelector(c.root);if(!r)return;
var code=r.querySelector('[data-wfmp-code]'),btn=r.querySelector('[data-wfmp-copy]'),ok=r.querySelector('[data-wfmp-copied]'),st=r.querySelector('[data-wfmp-status]');
if(btn){btn.addEventListener('click',function(){code.select();var done=function(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true;},2500);}};
if(navigator.clipboard){navigator.clipboard.writeText(code.value).then(done,function(){document.execCommand('copy');done();});}else{document.execCommand('copy');done();}});}
var tm=r.querySelector('[data-wfmp-timer]'),left=r.querySelector('[data-wfmp-left]');
function tick(){if(!tm||!c.expires)return;var s=c.expires-Math.floor(Date.now()/1000);if(s<=0){tm.hidden=true;st.textContent=c.expired;return false;}
var h=Math.floor(s/3600),m=Math.floor(s%3600/60),x=s%60,p=function(n){return(n<10?'0':'')+n;};left.textContent=(h?h+':':'')+p(m)+':'+p(x);tm.hidden=false;return true;}
if(tick()){setInterval(tick,1000);}
if(!c.poll)return;var busy=false,n=0,t=null;function later(ms){clearTimeout(t);t=setTimeout(poll,ms);}
function poll(){if(busy)return;busy=true;var f=new FormData();f.append('action',c.action);f.append('order_id',c.order);f.append('key',c.key);
fetch(c.ajax,{method:'POST',body:f,credentials:'same-origin'}).then(function(x){return x.json();}).then(function(j){busy=false;
if(j&&j.success&&j.data&&j.data.paid){st.textContent=c.paid;if(j.data.redirect){setTimeout(function(){location.href=j.data.redirect;},800);}return;}
if(j&&j.success&&j.data&&j.data.failed){st.textContent=j.data.message;var rt=r.querySelector('[data-wfmp-retry]');if(rt){rt.hidden=false;}return;}
n++;later(n<20?5000:15000);}).catch(function(){busy=false;later(15000);});}
window.addEventListener('message',function(e){if(/mercado(pago|libre)\.com/.test(e.origin||'')){later(1500);}});
later(5000);})();
JS;
	}

	public static function ajax_status(): void {
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$key      = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$order    = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order || '' === $key || ! hash_equals( $order->get_order_key(), $key ) || ! WFMP_Sync::is_ours( $order ) ) {
			wp_send_json_error( array(), 403 );
		}

		// Um pedido não paga em segundos: no máximo uma consulta à API a cada 10 s.
		$lock = 'wfmp_poll_' . $order_id;
		if ( ! get_transient( $lock ) && ! $order->is_paid() ) {
			set_transient( $lock, 1, 10 );
			try {
				WFMP_Sync::refresh( $order, 'polling' );
				$order = wc_get_order( $order_id );
			} catch ( WFMP_Exception $e ) {
				WFMP_Logger::log( sprintf( 'Pedido %d: consulta pela página falhou: %s', $order_id, $e->getMessage() ), 'warning' );
			}
		}

		$paid   = $order instanceof WC_Order && $order->is_paid();
		$failed = $order instanceof WC_Order && ! $paid && $order->has_status( array( 'failed', 'cancelled' ) );
		wp_send_json_success(
			array(
				'paid'     => $paid,
				'failed'   => $failed,
				'message'  => $failed ? __( 'O pagamento não foi aprovado.', 'wooflow-mercadopago' ) : '',
				'redirect' => $paid ? $order->get_checkout_order_received_url() : '',
				'retry'    => $failed ? $order->get_checkout_payment_url() : '',
			)
		);
	}
}
