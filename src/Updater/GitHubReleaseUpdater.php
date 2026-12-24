<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Updater;

/**
 * Self-contained: nothing else in the plugin refers to this class except its line in the main file.
 */
final class GitHubReleaseUpdater {
	private const UPDATE_URI = 'https://github.com/casoware/custom-choices';

	private const API_URL = 'https://api.github.com/repos/casoware/custom-choices/releases/latest';

	private const ASSET_NAME = 'casoware-custom-choices.zip';

	private const PLUGIN_SLUG = 'casoware-custom-choices';

	private const CACHE_KEY = 'cwchoice_github_release';

	public static function register(): void {
		add_filter( 'update_plugins_github.com', array( self::class, 'filter_update' ), 20, 4 );
		add_filter( 'plugins_api', array( self::class, 'filter_plugin_information' ), 20, 3 );
	}

	/**
	 * Supply update data for WordPress's Update URI system.
	 *
	 * @param array<string, mixed>|false $update Existing update data.
	 * @param array<string, mixed>       $plugin_data Plugin headers.
	 * @param string                     $plugin_file Plugin basename.
	 * @param string[]                   $locales Installed locales.
	 * @return array<string, mixed>|false
	 */
	public static function filter_update( $update, array $plugin_data, string $plugin_file, array $locales ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! self::is_this_plugin( $plugin_data, $plugin_file ) ) {
			return $update;
		}

		$release = self::latest_release();

		if ( null === $release ) {
			return false;
		}

		return array(
			'slug'         => self::PLUGIN_SLUG,
			'version'      => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['package'],
			'requires_php' => '8.3',
		);
	}

	/**
	 * Provide the plugin-information modal for this externally hosted plugin.
	 *
	 * @param false|object|array<string, mixed> $result Existing API result.
	 * @param string                            $action Plugin API action.
	 * @param object                            $args API arguments.
	 * @return false|object|array<string, mixed>
	 */
	public static function filter_plugin_information( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action || self::PLUGIN_SLUG !== (string) ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = self::latest_release();
		$version = null !== $release ? $release['version'] : CWCHOICE_VERSION;
		$package = null !== $release ? $release['package'] : '';
		$url     = null !== $release ? $release['html_url'] : self::UPDATE_URI;

		$info = (object) array(
			'name'          => 'Casoware Custom Choices',
			'slug'          => self::PLUGIN_SLUG,
			'version'       => $version,
			'author'        => '<a href="https://github.com/casoware">casoware</a>',
			'homepage'      => self::UPDATE_URI,
			'url'           => $url,
			'requires'      => '7.1',
			'requires_php'  => '8.3',
			'download_link' => $package,
			'external'      => true,
			'sections'      => array(
				'description' => '<p>' . esc_html__( 'Product options, accessories, kits and guided builds for WooCommerce, in which every paid or supplied choice is a real product with its own SKU, price and stock.', 'casoware-custom-choices' ) . '</p>',
				'changelog'   => '<p>' . esc_html__( 'See the GitHub Releases page for release notes and downloadable packages.', 'casoware-custom-choices' ) . '</p>',
			),
		);

		if ( null !== $release && '' !== $release['published_at'] ) {
			$info->last_updated = $release['published_at'];
		}

		return $info;
	}

	/**
	 * @param array<string, mixed> $plugin_data Plugin headers.
	 * @param string               $plugin_file Plugin basename.
	 */
	private static function is_this_plugin( array $plugin_data, string $plugin_file ): bool {
		return defined( 'CWCHOICE_FILE' )
			&& plugin_basename( CWCHOICE_FILE ) === $plugin_file
			&& self::UPDATE_URI === (string) ( $plugin_data['UpdateURI'] ?? '' );
	}

	/**
	 * Fetch and normalize the latest stable GitHub Release.
	 *
	 * GitHub's /releases/latest endpoint ignores drafts and prereleases. Results
	 * are cached so normal WordPress update checks do not consume unnecessary
	 * GitHub API requests.
	 *
	 * @return array<string, string>|null
	 */
	private static function latest_release(): ?array {
		$cached = get_site_transient( self::CACHE_KEY );

		if ( is_array( $cached ) && isset( $cached['version'], $cached['package'], $cached['html_url'] ) ) {
			return $cached;
		}

		if ( 'unavailable' === $cached ) {
			return null;
		}

		$response = wp_remote_get(
			self::API_URL,
			array(
				'timeout' => 8,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'Casoware-Custom-Choices/' . CWCHOICE_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) || empty( $data['tag_name'] ) || empty( $data['html_url'] ) || empty( $data['assets'] ) || ! is_array( $data['assets'] ) ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$version = ltrim( sanitize_text_field( (string) $data['tag_name'] ), 'vV' );

		if ( ! preg_match( '/^\d+\.\d+\.\d+$/', $version ) ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$package = '';

		foreach ( $data['assets'] as $asset ) {
			if (
				is_array( $asset )
				&& self::ASSET_NAME === (string) ( $asset['name'] ?? '' )
				&& ! empty( $asset['browser_download_url'] )
			) {
				$package = esc_url_raw( (string) $asset['browser_download_url'] );
				break;
			}
		}

		if ( '' === $package ) {
			set_site_transient( self::CACHE_KEY, 'unavailable', 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$release = array(
			'version'      => $version,
			'package'      => $package,
			'html_url'     => esc_url_raw( (string) $data['html_url'] ),
			'published_at' => sanitize_text_field( (string) ( $data['published_at'] ?? '' ) ),
		);

		set_site_transient( self::CACHE_KEY, $release, HOUR_IN_SECONDS );

		return $release;
	}
}
