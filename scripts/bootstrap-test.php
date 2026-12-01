<?php
/**
 * Stubs mínimos do WordPress para os testes puros (sem WordPress, sem rede).
 */
define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['wfmp_options'] = array();
$GLOBALS['wfmp_fails']   = 0;
$GLOBALS['wfmp_checks']  = 0;

class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string { return $this->message; }
}

function __( $text ) { return $text; }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function wp_json_encode( $data ) { return json_encode( $data ); }
function get_option( $name, $default = false ) { return $GLOBALS['wfmp_options'][ $name ] ?? $default; }
function wc_format_decimal( $n ) { return (string) $n; }
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }

function check( string $label, $got, $want ): void {
	++$GLOBALS['wfmp_checks'];
	if ( $got === $want ) {
		echo "  ok   $label\n";
		return;
	}
	++$GLOBALS['wfmp_fails'];
	echo "  FAIL $label\n       got:  " . var_export( $got, true ) . "\n       want: " . var_export( $want, true ) . "\n";
}

function finish(): void {
	echo "\n{$GLOBALS['wfmp_checks']} checks, {$GLOBALS['wfmp_fails']} falhas\n";
	exit( $GLOBALS['wfmp_fails'] ? 1 : 0 );
}
