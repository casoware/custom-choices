<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

/** A copy of every registered hook and of the counters behind did_action(). */
final class HookState {
	private const GLOBALS = array( 'wp_actions', 'wp_filters', 'wp_current_filter' );

	/**
	 * @param array<string, \WP_Hook>     $hooks
	 * @param array<string, array<mixed>> $counters
	 */
	private function __construct( private readonly array $hooks, private readonly array $counters ) {}

	public static function capture(): self {
		$counters = array();

		foreach ( self::GLOBALS as $name ) {
			$counters[ $name ] = $GLOBALS[ $name ];
		}

		return new self( self::copy( $GLOBALS['wp_filter'] ), $counters );
	}

	public function restore(): void {
		$GLOBALS['wp_filter'] = self::copy( $this->hooks ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride

		foreach ( $this->counters as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
	}

	/**
	 * @param array<string, \WP_Hook> $hooks
	 * @return array<string, \WP_Hook>
	 */
	private static function copy( array $hooks ): array {
		return array_map( static fn( \WP_Hook $hook ): \WP_Hook => clone $hook, $hooks );
	}
}
