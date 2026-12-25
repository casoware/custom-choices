<?php
/**
 * The part of WP-CLI that the commands use, for the static analysis.
 */

declare( strict_types=1 );

// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- Only the signatures matter.

class WP_CLI {
	/**
	 * @param callable             $handler
	 * @param array<string, mixed> $args
	 */
	public static function add_command( string $name, $handler, array $args = array() ): bool {
		return true;
	}

	public static function line( string $message = '' ): void {}

	public static function halt( int $return_code ): never {
		exit;
	}
}
