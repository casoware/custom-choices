<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use WP_Block;

/** The form as a block. Without a product of its own it shows the one of the page or of the list around it. */
final readonly class Block {
	public const NAME = 'casoware-custom-choices/configurator';

	public function __construct( private Placement $placement ) {}

	public function register(): void {
		add_action( 'init', array( $this, 'register_type' ) );
	}

	public function register_type(): void {
		register_block_type( dirname( CWCHOICE_FILE ) . '/build/block', array( 'render_callback' => array( $this, 'render' ) ) );
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function render( array $attributes, string $content, WP_Block $block ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$product = absint( $attributes['productId'] ?? 0 );
		$html    = $this->placement->show( 0 === $product ? absint( $block->context['postId'] ?? 0 ) : $product );

		return '' === $html ? '' : '<div ' . get_block_wrapper_attributes() . ">$html</div>";
	}
}
