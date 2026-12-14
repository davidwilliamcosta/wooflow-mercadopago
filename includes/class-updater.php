<?php
/**
 * Atualizações pelo GitHub.
 *
 * O Freemius só entrega atualização de versão premium, e este plugin é grátis. As versões saem
 * como release pública em github.com/davidwilliamcosta/wooflow-mercadopago, com o zip anexado.
 *
 * O cabeçalho `Update URI` do arquivo principal faz o WordPress (5.8+) parar de consultar o
 * wordpress.org para este plugin e perguntar ao filtro `update_plugins_github.com`. Daí a tela
 * de Plugins, o "Atualizar agora", a atualização automática e o WP-CLI funcionam como em
 * qualquer plugin. Os detalhes da versão ("Ver detalhes") vêm de `plugins_api`.
 *
 * A atualização automática do WordPress vem ligada para este plugin: na primeira carga no painel
 * (instalação ou atualização para a 0.6.1+), o plugin entra na lista `auto_update_plugins`, a mesma
 * que o link "Ativar atualizações automáticas" grava. Isso acontece uma vez só (marca
 * `wfmp_auto_update_default`): se o lojista desligar depois, a escolha dele fica. Não usamos o
 * filtro `auto_update_plugin`, que forçaria o valor e tiraria o link da tela de Plugins.
 *
 * Desligar: constante `WFMP_DISABLE_UPDATER` ou filtro `wfmp_updater_enabled`.
 */

defined( 'ABSPATH' ) || exit;

final class WFMP_Updater {

	public const REPO        = 'davidwilliamcosta/wooflow-mercadopago';
	public const SLUG        = 'wooflow-mercadopago';
	public const CACHE_KEY   = 'wfmp_github_release';
	public const CACHE_TTL   = 6 * HOUR_IN_SECONDS;
	public const ERROR_TTL   = HOUR_IN_SECONDS;
	public const AUTO_FLAG   = 'wfmp_auto_update_default';
	private const ASSET_HOST = 'github.com';

	public static function register(): void {
		if ( defined( 'WFMP_DISABLE_UPDATER' ) && WFMP_DISABLE_UPDATER ) {
			return;
		}
		if ( ! apply_filters( 'wfmp_updater_enabled', true ) ) {
			return;
		}

		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 20, 3 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 0 );
		add_action( 'admin_init', array( __CLASS__, 'enable_auto_update_once' ) );
	}

	/**
	 * Liga a atualização automática deste plugin uma única vez por site.
	 *
	 * @return bool true quando ligou agora.
	 */
	public static function enable_auto_update_once(): bool {
		if ( '1' === get_option( self::AUTO_FLAG ) ) {
			return false;
		}

		// Atualização automática de plugins desligada no site inteiro (constante ou filtro): não mexe
		// e tenta de novo depois, caso o site libere.
		if ( function_exists( 'wp_is_auto_update_enabled_for_type' ) && ! wp_is_auto_update_enabled_for_type( 'plugin' ) ) {
			return false;
		}

		$file    = plugin_basename( WFMP_FILE );
		$enabled = (array) get_site_option( 'auto_update_plugins', array() );
		$changed = ! in_array( $file, $enabled, true );
		if ( $changed ) {
			$enabled[] = $file;
			update_site_option( 'auto_update_plugins', array_values( array_unique( $enabled ) ) );
		}

		update_option( self::AUTO_FLAG, '1' );

		return $changed;
	}

	/**
	 * `update_plugins_{hostname}`: devolve a versão publicada. O WordPress compara com a instalada
	 * e decide sozinho entre "há atualização" e "em dia".
	 *
	 * @param array|false $update      Resposta de outro filtro, se houver.
	 * @param array       $plugin_data Cabeçalhos do plugin.
	 * @param string      $plugin_file Caminho relativo do plugin.
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( WFMP_FILE ) !== $plugin_file ) {
			return $update;
		}

		$release = self::release();
		if ( null === $release ) {
			return $update;
		}

		return array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => $plugin_file,
			'version'      => $release['version'],
			'new_version'  => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'tested'       => $release['tested'],
			'requires'     => $release['requires'],
			'requires_php' => $release['requires_php'],
		);
	}

	/**
	 * `plugins_api`: janela "Ver detalhes" da tela de Plugins.
	 *
	 * @param false|object|array $result Resultado anterior.
	 * @param string             $action Ação pedida.
	 * @param object             $args   Argumentos (slug).
	 * @return false|object|array
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || ( $args->slug ?? '' ) !== self::SLUG ) {
			return $result;
		}

		$release = self::release();
		if ( null === $release ) {
			return $result;
		}

		$header = get_file_data( WFMP_FILE, array( 'Name' => 'Plugin Name', 'Description' => 'Description' ) );

		return (object) array(
			'name'          => $header['Name'],
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => '<a href="https://davidwilliam.studio/">David William da Costa</a>',
			'homepage'      => $release['url'],
			'requires'      => $release['requires'],
			'tested'        => $release['tested'],
			'requires_php'  => $release['requires_php'],
			'last_updated'  => $release['published'],
			'download_link' => $release['package'],
			'sections'      => array(
				'description' => '<p>' . esc_html( $header['Description'] ) . '</p>',
				'changelog'   => self::markdown_to_html( $release['notes'] ),
			),
		);
	}

	/** Depois de atualizar, a próxima checagem relê o GitHub. */
	public static function flush(): void {
		delete_site_transient( self::CACHE_KEY );
	}

	/**
	 * Última release pública, com cache. `null` quando não há release utilizável.
	 *
	 * @return array{version:string,package:string,url:string,notes:string,published:string,requires:string,tested:string,requires_php:string}|null
	 */
	public static function release(): ?array {
		$force  = is_admin() && isset( $_GET['force-check'] ) && current_user_can( 'update_plugins' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- só ignora o cache, como o próprio core.
		$cached = $force ? false : get_site_transient( self::CACHE_KEY );

		if ( is_array( $cached ) ) {
			return empty( $cached['version'] ) ? null : $cached;
		}

		$release = self::fetch();
		set_site_transient( self::CACHE_KEY, $release ?? array( 'version' => '' ), null === $release ? self::ERROR_TTL : self::CACHE_TTL );

		return $release;
	}

	/** @return array|null */
	private static function fetch(): ?array {
		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WooFlow-MercadoPago/' . WFMP_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			self::log( 'consulta da release falhou: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) );
			return null;
		}

		$release = self::parse_release( json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
		if ( null === $release ) {
			self::log( 'release sem versão ou sem o zip do plugin.' );
			return null;
		}

		$readme = wp_remote_get(
			'https://raw.githubusercontent.com/' . self::REPO . '/' . rawurlencode( $release['tag'] ) . '/readme.txt',
			array( 'timeout' => 10 )
		);
		$headers = ( ! is_wp_error( $readme ) && 200 === (int) wp_remote_retrieve_response_code( $readme ) )
			? self::parse_readme( (string) wp_remote_retrieve_body( $readme ) )
			: array();

		unset( $release['tag'] );

		return $release + array(
			'requires'     => $headers['requires'] ?? '',
			'tested'       => $headers['tested'] ?? '',
			'requires_php' => $headers['requires_php'] ?? '',
		);
	}

	/**
	 * Extrai versão e zip da resposta de `releases/latest`. Rascunho e pré-release ficam de fora;
	 * o pacote tem de ser o zip anexado (`wooflow-mercadopago-<versão>.zip`), que já traz a pasta
	 * com o nome certo. O zip automático do código-fonte não serve: a pasta dele leva o nome do repo
	 * e o hash, e os testes e docs vão junto.
	 *
	 * @param mixed $data JSON decodificado.
	 * @return array{tag:string,version:string,package:string,url:string,notes:string,published:string}|null
	 */
	public static function parse_release( $data ): ?array {
		if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ) {
			return null;
		}

		$tag     = (string) ( $data['tag_name'] ?? '' );
		$version = ltrim( $tag, 'vV' );
		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			return null;
		}

		$expected = self::SLUG . '-' . $version . '.zip';
		$package  = '';
		foreach ( (array) ( $data['assets'] ?? array() ) as $asset ) {
			if ( is_array( $asset ) && ( $asset['name'] ?? '' ) === $expected ) {
				$package = (string) ( $asset['browser_download_url'] ?? '' );
				break;
			}
		}

		$prefix = 'https://' . self::ASSET_HOST . '/' . self::REPO . '/releases/download/';
		if ( ! str_starts_with( $package, $prefix ) ) {
			return null;
		}

		return array(
			'tag'       => $tag,
			'version'   => $version,
			'package'   => $package,
			'url'       => 'https://github.com/' . self::REPO . '/releases/tag/' . rawurlencode( $tag ),
			'notes'     => (string) ( $data['body'] ?? '' ),
			'published' => (string) ( $data['published_at'] ?? '' ),
		);
	}

	/**
	 * Cabeçalhos de requisito do readme.txt da tag.
	 *
	 * @return array{requires?:string,tested?:string,requires_php?:string}
	 */
	public static function parse_readme( string $readme ): array {
		$map = array(
			'requires'     => 'Requires at least',
			'tested'       => 'Tested up to',
			'requires_php' => 'Requires PHP',
		);
		$out = array();
		foreach ( $map as $key => $label ) {
			if ( preg_match( '/^' . preg_quote( $label, '/' ) . ':\s*([0-9.]+)\s*$/mi', $readme, $m ) ) {
				$out[ $key ] = $m[1];
			}
		}
		return $out;
	}

	/**
	 * Markdown simples das notas da release (parágrafos, listas com `-`/`*`, **negrito**, `código`)
	 * para HTML. Escapa tudo antes de formatar.
	 */
	public static function markdown_to_html( string $markdown ): string {
		$html    = '';
		$in_list = false;

		foreach ( preg_split( '/\R/', trim( $markdown ) ) as $line ) {
			$line = trim( $line );
			$text = preg_replace(
				array( '/\*\*(.+?)\*\*/', '/`(.+?)`/' ),
				array( '<strong>$1</strong>', '<code>$1</code>' ),
				esc_html( preg_replace( '/^[-*]\s+/', '', $line ) )
			);

			if ( preg_match( '/^[-*]\s+/', $line ) ) {
				$html   .= $in_list ? '' : '<ul>';
				$html   .= '<li>' . $text . '</li>';
				$in_list = true;
				continue;
			}

			if ( $in_list ) {
				$html   .= '</ul>';
				$in_list = false;
			}
			if ( '' !== $line ) {
				$html .= '<p>' . $text . '</p>';
			}
		}

		return $html . ( $in_list ? '</ul>' : '' );
	}

	private static function log( string $message ): void {
		if ( class_exists( 'WFMP_Logger' ) ) {
			WFMP_Logger::log( 'Atualizações: ' . $message, 'warning' );
		}
	}
}
