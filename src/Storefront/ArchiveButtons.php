<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\QuoteService;
use Throwable;
use WC_Product;

/**
 * The button of a product in a list. A product with a required choice leads to its page as "Configure"; one with only
 * optional choices can be added from the list as before. When nobody can say what a product asks for, its button leads
 * to its page, too; its purchase is refused there and the log says why.
 */
final class ArchiveButtons {
	/** Answers of this request. A list asks several times for each product. */
	private const CACHE = 'cwchoice_request';

	private const PLAIN     = 0;
	private const CONFIGURE = 1;
	private const UNKNOWN   = 2;

	/** Products that are looked at together. */
	private const BATCH = 100;

	/** @var array<int, true> Posts that WordPress loaded in groups and that no button has asked about. */
	private array $loaded = array();

	public function __construct( private readonly QuoteService $quotes ) {}

	public function register(): void {
		wp_cache_add_non_persistent_groups( self::CACHE );

		add_filter( 'update_post_metadata_cache', array( $this, 'remember' ), 10, 2 );
		add_filter( 'woocommerce_product_has_options', array( $this, 'has_options' ), 10, 2 );
		add_filter( 'woocommerce_product_supports', array( $this, 'supports' ), 10, 3 );
		add_filter( 'woocommerce_product_add_to_cart_url', array( $this, 'url' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', array( $this, 'text' ), 10, 2 );
		add_filter( 'woocommerce_product_add_to_cart_description', array( $this, 'description' ), 10, 2 );
	}

	/**
	 * WordPress loads the metadata of a list in one go, whoever shows the list: shop, shortcode, block or REST route. This
	 * filter is the one place that sees all of them. It only takes a note, and changes nothing.
	 */
	public function remember( mixed $check, mixed $ids ): mixed {
		if ( is_array( $ids ) && count( $ids ) > 1 ) {
			$this->loaded = array_slice( array_fill_keys( array_map( intval( ... ), $ids ), true ) + $this->loaded, 0, self::BATCH, true );
		}

		return $check;
	}

	public function has_options( mixed $has_options, mixed $product ): mixed {
		return $has_options || self::PLAIN !== $this->state( $product );
	}

	public function supports( mixed $supports, mixed $feature, mixed $product ): mixed {
		return $supports && 'ajax_add_to_cart' === $feature && self::PLAIN !== $this->state( $product ) ? false : $supports;
	}

	public function url( mixed $url, mixed $product ): mixed {
		return $product instanceof WC_Product && self::PLAIN !== $this->state( $product ) ? $product->get_permalink() : $url;
	}

	public function text( mixed $text, mixed $product ): mixed {
		return match ( $this->offered_state( $product ) ) {
			self::CONFIGURE => __( 'Configure', 'casoware-custom-choices' ),
			self::UNKNOWN   => __( 'Read more', 'casoware-custom-choices' ),
			default         => $text,
		};
	}

	/** What a screen reader says for the button. */
	public function description( mixed $text, mixed $product ): mixed {
		$name = $product instanceof WC_Product ? $product->get_name() : '';

		return match ( $this->offered_state( $product ) ) {
			/* translators: %s: name of a product. */
			self::CONFIGURE => sprintf( __( 'Configure &ldquo;%s&rdquo;', 'casoware-custom-choices' ), $name ),
			/* translators: %s: name of a product. */
			self::UNKNOWN   => sprintf( __( 'Read more about &ldquo;%s&rdquo;', 'casoware-custom-choices' ), $name ),
			default         => $text,
		};
	}

	/** What cannot be bought at all keeps the text of WooCommerce. */
	private function offered_state( mixed $product ): int {
		$state = $this->state( $product );

		return self::PLAIN !== $state && $product instanceof WC_Product && $product->is_purchasable() && $product->is_in_stock() ? $state : self::PLAIN;
	}

	private function state( mixed $product ): int {
		if ( ! $product instanceof WC_Product || $product->get_id() <= 0 ) {
			return self::PLAIN;
		}

		$id    = $product->get_id();
		$state = wp_cache_get( $id, self::CACHE );

		if ( is_int( $state ) ) {
			return $state;
		}

		$hosts = array( $id => $product->is_type( 'variation' ) ? array( $product->get_parent_id(), $id ) : array( $id, null ) );

		// The first button asks for the whole list.
		foreach ( array_keys( $this->loaded ) as $other ) {
			if ( 'product' === get_post_type( $other ) && ! is_int( wp_cache_get( $other, self::CACHE ) ) ) {
				$hosts += array( $other => array( $other, null ) );
			}
		}

		$this->loaded = array();

		foreach ( $this->quotes->need_configuration( $hosts, is_shown: true ) as $host => $answer ) {
			wp_cache_set( $host, $answer instanceof Throwable ? self::UNKNOWN : ( $answer ? self::CONFIGURE : self::PLAIN ), self::CACHE );
		}

		$state = wp_cache_get( $id, self::CACHE );

		return is_int( $state ) ? $state : self::PLAIN;
	}
}
