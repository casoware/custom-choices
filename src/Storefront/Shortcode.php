<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

/** `[cwchoice_configurator product="ID"]`. On a product page the ID can be left out. */
final readonly class Shortcode {
	public const NAME = 'cwchoice_configurator';

	public function __construct( private Placement $placement ) {}

	public function register(): void {
		add_shortcode( self::NAME, array( $this, 'render' ) );
	}

	/**
	 * @param array<string, string>|string $attributes Empty text when there are none.
	 */
	public function render( array|string $attributes ): string {
		$product = is_array( $attributes ) && isset( $attributes['product'] ) ? $attributes['product'] : ( 'product' === get_post_type() ? get_the_ID() : 0 );

		return $this->placement->show( absint( $product ) );
	}
}
