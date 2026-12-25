<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Throwable;
use WC_Product_Simple;
use WC_Tax;
use WP_REST_Request;

/** Creates the product behind a part or a service, so that an author does not have to leave the definition. */
final readonly class ProductsCreation {
	public const KINDS = array( 'part', 'service' );

	/** WooCommerce keeps a SKU in a column of this length. */
	private const MAX_SKU = 100;

	/** WordPress has no limit for a name; this keeps it readable. */
	private const MAX_NAME = 200;

	/** Whole digits of a price. */
	private const MAX_DIGITS = 9;

	/** Name of the lease that every creation holds. */
	public const LEASE = 'product:create';

	/** Life of the lease, far longer than WooCommerce takes to save a product. */
	private const LEASE_SECONDS = 30;

	/** Seconds to wait for another request that creates a product. */
	private const WAIT_SECONDS = 5;

	/** Whether the user may create products at all. */
	public static function is_allowed(): bool {
		return current_user_can( get_post_type_object( 'product' )->cap->create_posts );
	}

	/**
	 * What is wrong with the entries.
	 *
	 * @return array<string, array{string, string}> Code and message by the name of the entry.
	 */
	public static function problems( WP_REST_Request $request ): array {
		$found = array();
		$price = trim( (string) $request['price'] );

		if ( '' === self::name( $request ) ) {
			$found['name'] = array( 'required', __( 'Enter a name.', 'casoware-custom-choices' ) );
		} elseif ( mb_strlen( self::name( $request ) ) > self::MAX_NAME ) {
			$found['name'] = array( 'too_long', __( 'The name is too long.', 'casoware-custom-choices' ) );
		}

		if ( '' === self::sku( $request ) ) {
			$found['sku'] = array( 'required', __( 'Enter a SKU. Orders and stock name the part by it.', 'casoware-custom-choices' ) );
		} elseif ( mb_strlen( self::sku( $request ) ) > self::MAX_SKU ) {
			$found['sku'] = array( 'too_long', __( 'The SKU is too long.', 'casoware-custom-choices' ) );
		}

		if ( '' === $price && $request['publish'] ) {
			$found['price'] = array( 'required', __( 'Enter a price. Without one nobody can buy the product; 0 is a price.', 'casoware-custom-choices' ) );
		} elseif ( '' !== $price && 1 !== preg_match( self::price_pattern(), $price ) ) {
			/* translators: %d: number of digits. */
			$found['price'] = array( 'invalid_format', sprintf( _n( 'Enter the price as a number with at most %d decimal.', 'Enter the price as a number with at most %d decimals.', wc_get_price_decimals(), 'casoware-custom-choices' ), wc_get_price_decimals() ) );
		}

		if ( ! in_array( self::tax_class( $request ), array( '', ...WC_Tax::get_tax_class_slugs() ), true ) ) {
			$found['taxClass'] = array( 'invalid_reference', __( 'There is no such tax class.', 'casoware-custom-choices' ) );
		}

		return $found;
	}

	/**
	 * Name of the product that has the SKU.
	 *
	 * @return string|null Null when the SKU is free.
	 */
	public static function owner_of_sku( WP_REST_Request $request ): ?string {
		$sku = self::sku( $request );

		return wc_product_has_unique_sku( 0, $sku ) ? null : html_entity_decode( (string) get_post_field( 'post_title', wc_get_product_id_by_sku( $sku ), 'raw' ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Create the product unless one has its SKU. Creations run one after the other, because saves at the same
	 * moment deadlock in the SKU lock of WooCommerce, also when their SKUs differ.
	 *
	 * @param WP_REST_Request $request Without problems.
	 * @return int|null Its ID. Null when another product has the SKU; nothing is left behind then.
	 * @throws Refused With lease_busy when other creations keep the lease too long.
	 * @throws Throwable When WooCommerce cannot store it.
	 */
	public static function create( WP_REST_Request $request, Leases $leases ): ?int {
		return $leases->hold(
			self::LEASE,
			self::LEASE_SECONDS,
			self::WAIT_SECONDS,
			static fn(): ?int => null === self::owner_of_sku( $request ) ? self::save( $request ) : null
		);
	}

	/**
	 * A simple product that is sold only as a part of others, and that no list of the shop shows.
	 *
	 * @return int|null Null when the SKU was taken on a way that knows no lease, such as the product screen.
	 * @throws Throwable When WooCommerce cannot store it.
	 */
	private static function save( WP_REST_Request $request ): ?int {
		$product = new WC_Product_Simple();

		try {
			$product->set_name( self::name( $request ) );
			$product->set_sku( self::sku( $request ) );
			$product->set_regular_price( trim( (string) $request['price'] ) );
			$product->set_tax_class( self::tax_class( $request ) );
			$product->set_virtual( 'service' === $request['kind'] );
			$product->set_catalog_visibility( 'hidden' );
			$product->set_status( $request['publish'] && current_user_can( get_post_type_object( 'product' )->cap->publish_posts ) ? 'publish' : 'draft' );
			$product->update_meta_data( SalesModes::META, 'component_only' );

			return $product->save();
		} catch ( Throwable $error ) {
			// WooCommerce takes the SKU for one of several requests and says to the others no more than that it failed.
			if ( null !== self::owner_of_sku( $request ) ) {
				return null;
			}

			throw $error;
		}
	}

	private static function name( WP_REST_Request $request ): string {
		return trim( (string) preg_replace( '/[\p{C}\p{Z}\s]+/u', ' ', wp_check_invalid_utf8( (string) $request['name'] ) ) );
	}

	private static function sku( WP_REST_Request $request ): string {
		return trim( wc_clean( (string) $request['sku'] ) );
	}

	private static function tax_class( WP_REST_Request $request ): string {
		return 'standard' === $request['taxClass'] ? '' : (string) $request['taxClass'];
	}

	private static function price_pattern(): string {
		$decimals = wc_get_price_decimals();

		return '/^\d{1,' . self::MAX_DIGITS . '}' . ( $decimals > 0 ? "(\\.\\d{1,$decimals})?" : '' ) . '$/D';
	}
}
