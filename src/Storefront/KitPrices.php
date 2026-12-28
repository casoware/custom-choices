<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Quote\PriceRange;
use Casoware\CustomChoices\Quote\QuoteService;
use WC_Product;

/**
 * The price that a page shows for a product with required choices that cost something, such as a kit: what it costs
 * with them, from the cheapest to the dearest, or "Configure for price". Nobody can buy it at its own price.
 *
 * It only writes. The price of the product, the cart and what is charged stay as they are.
 */
final readonly class KitPrices {
	/** Answers of this request. A page asks several times for each product. */
	private const CACHE = 'cwchoice_prices';

	/** Kept for a product with a price of its own. */
	private const OWN = 'own';

	/** Not a variation: whoever chose one sees what it costs alone, and the total with the choices below the form. */
	private const TYPES = array( 'simple', 'variable' );

	public function __construct(
		private QuoteService $quotes,
		private ListedProducts $listed,
	) {}

	public function register(): void {
		wp_cache_add_non_persistent_groups( self::CACHE );

		add_filter( 'woocommerce_get_price_html', array( $this, 'text' ), 10, 2 );
		add_filter( 'woocommerce_show_variation_price', array( $this, 'show_variation_price' ), 10, 2 );
		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'offer' ), 10, 2 );
	}

	public function text( mixed $html, mixed $product ): mixed {
		// In the lists of products for staff, a price is the one that they enter.
		$range = is_admin() && ! wp_doing_ajax() ? null : $this->range( $product );

		if ( null === $range || ! $product instanceof WC_Product ) {
			return $html;
		}

		if ( null === $range->from || null === $range->to ) {
			return '<span class="cwchoice-configure-price">' . esc_html__( 'Configure for price', 'casoware-custom-choices' ) . '</span>';
		}

		$suffix = self::suffix( $product, $range );

		if ( ! $range->is_one_price() ) {
			return wc_format_price_range( self::decimal( $range->from ), self::decimal( $range->to ) ) . $suffix;
		}

		// Choices that turn out to cost nothing leave the text of WooCommerce, with its crossed out price.
		return self::decimal( $range->from ) === wc_format_decimal( wc_get_price_to_display( $product ), wc_get_price_decimals() ) && $product->get_price_suffix() === $suffix
			? $html
			: wc_price( (float) self::decimal( $range->from ) ) . $suffix;
	}

	/** Without this, the range would stay above the form when all variations cost the same. */
	public function show_variation_price( mixed $is_shown, mixed $product ): mixed {
		return true === $is_shown || null === $this->range( $product ) ? $is_shown : true;
	}

	/**
	 * The text behind the price. WooCommerce would calculate the amounts in it with the tax rate of the product, but each
	 * line has its own. Without one amount for all ways there is no such text, as for the range of a variable product.
	 */
	private static function suffix( WC_Product $product, PriceRange $range ): string {
		$price = self::decimal( $range->subtotal );

		if ( ! PriceRange::needs_taxes() ) {
			return $product->get_price_suffix( $price );
		}

		if ( null === $range->with_tax || null === $range->without_tax ) {
			return '';
		}

		$amounts = array(
			'{price_including_tax}' => wc_price( (float) self::decimal( $range->with_tax ) ),
			'{price_excluding_tax}' => wc_price( (float) self::decimal( $range->without_tax ) ),
		);
		$written = static fn( mixed $text ): string => strtr( (string) $text, $amounts );
		add_filter( 'option_woocommerce_price_display_suffix', $written );

		try {
			return $product->get_price_suffix( $price );
		} finally {
			remove_filter( 'option_woocommerce_price_display_suffix', $written );
		}
	}

	/**
	 * What search engines read.
	 *
	 * @param mixed $offer Of schema.org.
	 */
	public function offer( mixed $offer, mixed $product ): mixed {
		$range = is_array( $offer ) ? $this->range( $product ) : null;

		if ( null === $range ) {
			return $offer;
		}

		$price = $offer['priceSpecification'][0] ?? array();
		$offer = array_diff_key( $offer, array_flip( array( 'price', 'lowPrice', 'highPrice', 'priceSpecification' ) ) );

		if ( null === $range->from || null === $range->to ) {
			return array_diff_key( $offer, array_flip( array( 'priceCurrency', 'priceValidUntil' ) ) );
		}

		if ( ! $range->is_one_price() ) {
			return array(
				'@type'     => 'AggregateOffer',
				'lowPrice'  => self::decimal( $range->from ),
				'highPrice' => self::decimal( $range->to ),
			) + $offer;
		}

		$amount = array( 'price' => self::decimal( $range->from ) );

		return $amount + $offer + array( 'priceSpecification' => array( $amount + $price ) );
	}

	private function range( mixed $product ): ?PriceRange {
		if ( ! $product instanceof WC_Product || $product->get_id() <= 0 || ! in_array( $product->get_type(), self::TYPES, true ) || '' === $product->get_price() ) {
			return null;
		}

		$id   = $product->get_id();
		$kept = wp_cache_get( $id, self::CACHE );

		if ( false === $kept ) {
			// The first price asks for the whole list.
			$listed = $this->listed->with( $id, 0, self::CACHE );
			$hosts  = array_filter( $listed, static fn( array $host ): bool => null === $host[1] );

			foreach ( $this->quotes->price_ranges( $hosts, array_diff_key( $listed, $hosts ) ) as $host => $range ) {
				wp_cache_set( $host, $range ?? self::OWN, self::CACHE );
			}

			$kept = wp_cache_get( $id, self::CACHE );
		}

		return $kept instanceof PriceRange ? $kept : null;
	}

	/**
	 * @param int $amount Minor units.
	 */
	private static function decimal( int $amount ): string {
		$decimals = wc_get_price_decimals();

		return wc_format_decimal( $amount / 10 ** $decimals, $decimals );
	}
}
