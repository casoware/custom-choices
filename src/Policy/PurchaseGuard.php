<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Throwable;
use WC_Product;
use WP_Error;

/**
 * Refuses to put a product into the cart on its own when it is sold only as a component, not at all, or only with
 * choices, and when another plugin charges for options beside its choices.
 *
 * `woocommerce_add_cart_item_data` runs for every add, also for the Store API and for code that calls the cart
 * directly. A repeated order fills the cart without it and asks the validation filter. Whether WooCommerce calls the
 * product purchasable is never changed: it would throw the rows of a group out of a loaded cart.
 */
final readonly class PurchaseGuard {
	private const COMPONENT_ONLY = 'component_only';
	private const NOT_FOR_SALE   = 'not_for_sale';
	private const REQUIRED       = 'required';
	private const LINKED_ITEM    = 'linked_item';
	private const OWNER_CONFLICT = 'owner_conflict';
	private const ON_HOLD        = 'on_hold';

	public function __construct(
		private ChildAddContext $context,
		private HostRules $hosts,
	) {}

	public function register(): void {
		// After the extensions that add data, so that a claim to belong to a group is seen wherever it comes from.
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'guard_add' ), 1000, 4 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate' ), 10, 4 );

		// Staff who add a product to an order by hand.
		add_filter( 'woocommerce_ajax_add_order_item_validation', array( $this, 'validate_order_item' ), 10, 2 );
	}

	/**
	 * WooCommerce passes on what a client sent, such as no quantity at all.
	 *
	 * @param mixed $data Of the new row.
	 * @return mixed
	 * @throws Denial When the product may not be bought like this.
	 */
	public function guard_add( mixed $data, mixed $product_id, mixed $variation_id = 0, mixed $quantity = 1 ): mixed {
		if ( is_array( $data ) && array_key_exists( 'cwchoice', $data ) ) {
			if ( $this->context->permits( $data['cwchoice'], (int) $product_id, (int) $variation_id, (float) $quantity ) ) {
				return $data;
			}

			throw self::denial( self::LINKED_ITEM ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		}

		$refusal = $this->refusal( (int) $product_id, (int) $variation_id );

		if ( null !== $refusal ) {
			throw self::denial( $refusal ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
		}

		return $data;
	}

	/**
	 * The same for callers that only ask whether they may add.
	 */
	public function validate( mixed $passed, mixed $product_id, mixed $quantity = 1, mixed $variation_id = 0 ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$refusal = $passed ? $this->refusal( (int) $product_id, (int) $variation_id ) : null;

		if ( null === $refusal ) {
			return $passed;
		}

		wc_add_notice( self::message( $refusal ), 'error' );

		return false;
	}

	/**
	 * An order takes a component only as part of a build, as the cart does, and no product without the parts that it
	 * needs. The order screen has no place to choose them.
	 */
	public function validate_order_item( mixed $errors, mixed $product ): mixed {
		if ( ! $errors instanceof WP_Error || ! $product instanceof WC_Product ) {
			return $errors;
		}

		$refusal = self::sales_refusal( $product->get_id(), 0 );

		if ( null !== $refusal ) {
			$errors->add( Denial::PREFIX . $refusal, self::message( $refusal ) );
			return $errors;
		}

		$lacks = $this->hosts->lack_parts( array( 0 === $product->get_parent_id() ? array( $product->get_id(), null ) : array( $product->get_parent_id(), $product->get_id() ) ) )[0];

		if ( $lacks instanceof UnclearHost && $lacks->is_owned() ) {
			$errors->add( Denial::PREFIX . self::OWNER_CONFLICT, self::message( self::OWNER_CONFLICT ) );
		} elseif ( $lacks instanceof UnclearHost && $lacks->is_on_hold() ) {
			/* translators: %s: name of a product. */
			$errors->add( Denial::PREFIX . self::ON_HOLD, sprintf( __( '"%s" was not added: it needs parts from a definition of its choices that is paused or in the trash. Resume or publish the definition first, then order the product on its page.', 'casoware-custom-choices' ), $product->get_name() ) );
		} elseif ( $lacks instanceof Throwable ) {
			wc_get_logger()->critical( "Product {$product->get_id()} could not be checked before it was added to an order: " . $lacks->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			/* translators: %s: name of a product. */
			$errors->add( Denial::PREFIX . self::NOT_FOR_SALE, sprintf( __( '"%s" was not added: its choices cannot be read, so nobody knows which parts it needs. The log of WooCommerce says why.', 'casoware-custom-choices' ), $product->get_name() ) );
		} elseif ( $lacks ) {
			/* translators: 1: name of a product, 2: address of its page. */
			$errors->add( Denial::PREFIX . self::REQUIRED, sprintf( __( '"%1$s" was not added: it needs parts that have to be chosen, and this screen cannot choose them. Order it on its page in the shop: %2$s', 'casoware-custom-choices' ), $product->get_name(), $product->get_permalink() ) );
		}

		return $errors;
	}

	/**
	 * Which rows without a group may not be paid for, and why. The policy and the choices of a product can have
	 * changed since it was added. A cart without configurable products costs one statement, however long it is.
	 *
	 * @param array<string, array<string, mixed>> $rows Of the cart, by key.
	 * @return array<string, Denial> By key.
	 */
	public function refuse_rows( array $rows ): array {
		if ( array() === $rows ) {
			return array();
		}

		$refusals = $this->refusals( array_map( static fn( array $row ): array => array( (int) $row['product_id'], (int) $row['variation_id'] ), $rows ) );

		return array_map(
			static fn( string $code ): Denial => match ( $code ) {
				self::REQUIRED       => Denial::because( $code, __( 'This product now comes with options. Please choose them on its page, or remove it from your cart.', 'casoware-custom-choices' ), self::status( $code ) ),
				self::OWNER_CONFLICT,
				self::ON_HOLD        => Denial::because( $code, __( 'This product is not available at the moment. Please remove it from your cart, or try again later.', 'casoware-custom-choices' ), self::status( $code ) ),
				default              => self::denial( $code ),
			},
			array_filter( $refusals, is_string( ... ) )
		);
	}

	/** Why a product may not be kept for a purchase on its own, whatever there is to choose. */
	public function refuse_product( int $id ): ?Denial {
		$refusal = self::sales_refusal( $id, 0 );

		return null === $refusal ? null : self::denial( $refusal );
	}

	private function refusal( int $product_id, int $variation_id ): ?string {
		return $this->refusals( array( array( $product_id, $variation_id ) ) )[0];
	}

	/**
	 * When it cannot be found out for a product, the answer is no for this one.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int}> $hosts Product, and variation or 0.
	 * @return array<K, string|null> By the same key.
	 */
	private function refusals( array $hosts ): array {
		$refusals = array();
		$open     = array();

		foreach ( $hosts as $key => list( $product_id, $variation_id ) ) {
			// The cart accepts the ID of a variation in place of its product.
			if ( 0 === $variation_id && 'product_variation' === get_post_type( $product_id ) ) {
				$variation_id = $product_id;
				$product_id   = (int) wp_get_post_parent_id( $variation_id );
			}

			try {
				$refusals[ $key ] = self::sales_refusal( $product_id, $variation_id );
			} catch ( Throwable $error ) {
				$refusals[ $key ] = self::refuse_unknown( $product_id, $error );
			}

			if ( null === $refusals[ $key ] ) {
				$open[ $key ] = array( $product_id, 0 === $variation_id ? null : $variation_id );
			}
		}

		foreach ( $this->hosts->need_configuration( $open ) as $key => $answer ) {
			$refusals[ $key ] = match ( true ) {
				false === $answer                       => null,
				$answer instanceof Throwable && ! ( $answer instanceof UnclearHost && ( $answer->is_owned() || $answer->is_on_hold() ) ) => self::refuse_unknown( $open[ $key ][0], $answer ),
				// That it has choices is not told of a product whose page nobody can open.
				! HostPage::is_open( ...$open[ $key ] ) => self::NOT_FOR_SALE,
				true === $answer                        => self::REQUIRED,
				default                                 => $answer->is_owned() ? self::OWNER_CONFLICT : self::ON_HOLD,
			};
		}

		return $refusals;
	}

	private static function refuse_unknown( int $product_id, Throwable $error ): string {
		wc_get_logger()->critical( "Product $product_id could not be checked before a purchase: " . $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );

		return self::NOT_FOR_SALE;
	}

	private static function sales_refusal( int $product_id, int $variation_id ): ?string {
		$closed = array_filter( array( $variation_id, $product_id ), SalesPolicy::is_closed( ... ) );

		if ( array() === $closed ) {
			return null;
		}

		return SalesModes::sells_as_component( reset( $closed ) ) ? self::COMPONENT_ONLY : self::NOT_FOR_SALE;
	}

	private static function denial( string $code ): Denial {
		return Denial::because( $code, self::message( $code ), self::status( $code ) );
	}

	private static function status( string $code ): int {
		return match ( $code ) {
			self::REQUIRED       => 422,
			self::LINKED_ITEM,
			self::OWNER_CONFLICT,
			self::ON_HOLD        => 409,
			default              => 403,
		};
	}

	private static function message( string $code ): string {
		return match ( $code ) {
			self::REQUIRED       => __( 'Please choose the options of this product on its page first.', 'casoware-custom-choices' ),
			self::COMPONENT_ONLY => __( 'This product is only available as part of another product.', 'casoware-custom-choices' ),
			self::LINKED_ITEM    => __( 'This item belongs to a configured product and cannot be bought or changed on its own.', 'casoware-custom-choices' ),
			self::OWNER_CONFLICT,
			self::ON_HOLD        => __( 'This product is not available at the moment.', 'casoware-custom-choices' ),
			default              => __( 'This product is not for sale.', 'casoware-custom-choices' ),
		};
	}
}
