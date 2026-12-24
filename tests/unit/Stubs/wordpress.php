<?php
/**
 * The few WordPress functions that the classes under unit test call.
 */

declare( strict_types=1 );

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'CWCHOICE_VERSION', '0.0.0' );
	define( 'CWCHOICE_FILE', '/srv/plugins/casoware-custom-choices/casoware-custom-choices.php' );
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		return $text;
	}

	function esc_html__( string $text, string $domain = 'default' ): string {
		return htmlspecialchars( __( $text, $domain ), ENT_QUOTES ); // phpcs:ignore WordPress.WP.I18n
	}

	function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
		return json_encode( $value, $flags );
	}

	function esc_url_raw( string $url ): string {
		return $url;
	}

	function sanitize_text_field( string $value ): string {
		return trim( strip_tags( $value ) );
	}

	function plugin_basename( string $file ): string {
		return basename( dirname( $file ) ) . '/' . basename( $file );
	}

	function get_site_transient( string $key ): mixed {
		return $GLOBALS['cwchoice_test_transients'][ $key ] ?? false;
	}

	function set_site_transient( string $key, mixed $value, int $expiration ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$GLOBALS['cwchoice_test_transients'][ $key ] = $value;
		return true;
	}

	/**
	 * @param array<string, mixed> $args
	 */
	function wp_remote_get( string $url, array $args = array() ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$GLOBALS['cwchoice_test_requests'][] = $url;
		return $GLOBALS['cwchoice_test_response'];
	}

	function is_wp_error( mixed $thing ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return false;
	}

	/**
	 * @param array{code: int, body: string} $response
	 */
	function wp_remote_retrieve_response_code( array $response ): int {
		return $response['code'];
	}

	/**
	 * @param array{code: int, body: string} $response
	 */
	function wp_remote_retrieve_body( array $response ): string {
		return $response['body'];
	}

	function get_role( string $role ): ?object {
		return $GLOBALS['cwchoice_test_roles'][ $role ] ?? null;
	}
}
