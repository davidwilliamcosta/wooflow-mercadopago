<?php
/** php scripts/test-updater.php — leitura da release do GitHub e do readme da tag. */
require __DIR__ . '/bootstrap-test.php';
define( 'HOUR_IN_SECONDS', 3600 );
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
require dirname( __DIR__ ) . '/includes/class-updater.php';

$base = 'https://github.com/davidwilliamcosta/wooflow-mercadopago/releases/download/v0.6.0/';
$ok   = array(
	'tag_name'     => 'v0.6.0',
	'draft'        => false,
	'prerelease'   => false,
	'body'         => "Notas",
	'published_at' => '2026-12-14T12:00:00Z',
	'assets'       => array(
		array( 'name' => 'outro.zip', 'browser_download_url' => $base . 'outro.zip' ),
		array( 'name' => 'wooflow-mercadopago-0.6.0.zip', 'browser_download_url' => $base . 'wooflow-mercadopago-0.6.0.zip' ),
	),
);

echo "WFMP_Updater::parse_release\n";
$r = WFMP_Updater::parse_release( $ok );
check( 'versão sem o v', $r['version'] ?? null, '0.6.0' );
check( 'pacote é o zip anexado', $r['package'] ?? null, $base . 'wooflow-mercadopago-0.6.0.zip' );
check( 'url da release', $r['url'] ?? null, 'https://github.com/davidwilliamcosta/wooflow-mercadopago/releases/tag/v0.6.0' );
check( 'tag sem v também serve', WFMP_Updater::parse_release( array( 'tag_name' => '0.6.0' ) + $ok )['version'] ?? null, '0.6.0' );
check( 'rascunho ignorado', WFMP_Updater::parse_release( array( 'draft' => true ) + $ok ), null );
check( 'pré-release ignorada', WFMP_Updater::parse_release( array( 'prerelease' => true ) + $ok ), null );
check( 'tag fora do padrão ignorada', WFMP_Updater::parse_release( array( 'tag_name' => 'v0.6.0-beta' ) + $ok ), null );
check( 'sem o zip anexado ignorada', WFMP_Updater::parse_release( array( 'assets' => array() ) + $ok ), null );
check( 'zip de outra versão ignorado', WFMP_Updater::parse_release( array( 'tag_name' => 'v0.6.1' ) + $ok ), null );
$evil = $ok;
$evil['assets'][1]['browser_download_url'] = 'https://example.com/wooflow-mercadopago-0.6.0.zip';
check( 'pacote fora do repo recusado', WFMP_Updater::parse_release( $evil ), null );
$evil['assets'][1]['browser_download_url'] = 'https://github.com/outro/repo/releases/download/v0.6.0/wooflow-mercadopago-0.6.0.zip';
check( 'pacote de outro repo recusado', WFMP_Updater::parse_release( $evil ), null );
check( 'resposta não-array', WFMP_Updater::parse_release( null ), null );

echo "WFMP_Updater::parse_readme\n";
$h = WFMP_Updater::parse_readme( "=== X ===\nRequires at least: 6.4\nTested up to: 7.1\nRequires PHP: 8.1\nStable tag: 0.6.0\n" );
check( 'requires', $h['requires'] ?? null, '6.4' );
check( 'tested', $h['tested'] ?? null, '7.1' );
check( 'requires_php', $h['requires_php'] ?? null, '8.1' );
check( 'readme vazio', WFMP_Updater::parse_readme( '' ), array() );

echo "WFMP_Updater::markdown_to_html\n";
check( 'lista e negrito', WFMP_Updater::markdown_to_html( "**0.6.0**\n- um\n- `dois`\n\nfim" ), '<p><strong>0.6.0</strong></p><ul><li>um</li><li><code>dois</code></li></ul><p>fim</p>' );
check( 'HTML escapado', WFMP_Updater::markdown_to_html( '<script>x</script>' ), '<p>&lt;script&gt;x&lt;/script&gt;</p>' );
check( 'lista no fim fecha', WFMP_Updater::markdown_to_html( "* a" ), '<ul><li>a</li></ul>' );

finish();
