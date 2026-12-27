<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\AnswerText;
use Casoware\CustomChoices\Cart\GroupCart;
use Closure;

/**
 * Groups in the templates of the classic cart, checkout and cart widget. A part that is a choice has no row; its price is
 * in the one of the product that it was chosen for. Items stand below their main product, have no
 * number to change, and can only be removed when the build can do without them. The server says the same, see
 * NativeEdits.
 */
final readonly class ClassicCart {
	private const HANDLE = 'cwchoice-cart-classic';

	/** For the Mini-Cart block, whose own hooks would need the scripts of the Cart block on every page. */
	private const MINI_CART = 'cwchoice-mini-cart';

	/**
	 * @param Closure(): bool $may_have_groups Whether a cart of this store can have groups.
	 */
	public function __construct(
		private GroupCart $groups,
		private CartText $text,
		private Closure $may_have_groups,
	) {}

	public function register(): void {
		add_filter( 'woocommerce_cart_item_visible', array( $this, 'is_visible' ), 10, 2 );
		add_filter( 'woocommerce_checkout_cart_item_visible', array( $this, 'is_visible' ), 10, 2 );
		add_filter( 'woocommerce_widget_cart_item_visible', array( $this, 'is_visible' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'unit_price' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'subtotal' ), 10, 2 );
		add_filter( 'woocommerce_shipping_package_details_array', array( $this, 'package_names' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_class', array( $this, 'row_class' ), 10, 2 );
		add_filter( 'woocommerce_mini_cart_item_class', array( $this, 'row_class' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_remove_link', array( $this, 'remove_link' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_quantity', array( $this, 'quantity' ), 10, 3 );
		add_action( 'woocommerce_after_cart_item_name', array( $this, 'controls' ) );

		// After NativeEdits, which brings the rest of the group back or refuses.
		add_action( 'woocommerce_cart_item_restored', array( $this, 'confirm_undo' ), 20 );

		// A price that went down is in the rows before the widget reads them.
		add_action( 'woocommerce_before_mini_cart', array( $this, 'evaluate' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'render_block_woocommerce/mini-cart', array( $this, 'prepare_mini_cart' ) );
	}

	/** A part that another row shows as a choice has no row. */
	public function is_visible( mixed $is_visible, mixed $row ): mixed {
		return true === GroupRow::of( $this->groups, $row )?->is_choice() ? false : $is_visible;
	}

	public function unit_price( mixed $html, mixed $row ): mixed {
		$price = $this->price_of( $row );

		return null === $price ? $html : wc_price( $price->unit );
	}

	/** With the words about the tax as WooCommerce adds them to the subtotal of a product. */
	public function subtotal( mixed $html, mixed $row ): mixed {
		$price = $this->price_of( $row );

		if ( null === $price ) {
			return $html;
		}

		$has_tax = WC()->cart->display_prices_including_tax();
		$label   = $has_tax ? WC()->countries->inc_tax_or_vat() : WC()->countries->ex_tax_or_vat();

		return wc_price( $price->subtotal() ) . ( wc_prices_include_tax() !== $has_tax && $price->totals['line_subtotal_tax'] > 0 ? ' <small class="tax_label">' . esc_html( $label ) . '</small>' : '' );
	}

	/**
	 * What is in a parcel, when there is more than one. A choice is in the one of its row, or is named by itself.
	 *
	 * @param mixed $names   By cart key.
	 * @param mixed $package Of WooCommerce.
	 */
	public function package_names( mixed $names, mixed $package ): mixed {
		foreach ( is_array( $names ) ? array_keys( $names ) : array() as $key ) {
			$about = GroupRow::of( $this->groups, WC()->cart->get_cart_item( (string) $key ) );

			if ( true !== $about?->is_choice() ) {
				continue;
			}

			if ( isset( $package['contents'][ $about->shown_in() ] ) ) {
				unset( $names[ $key ] );
			} elseif ( '' !== $about->choice_text() ) {
				$names[ $key ] = esc_html( AnswerText::literal( $about->choice_text() ) );
			}
		}

		return $names;
	}

	private function price_of( mixed $row ): ?RowPrice {
		$about = GroupRow::of( $this->groups, $row );

		return null === $about ? null : RowPrice::of( $about );
	}

	public function row_class( mixed $classes, mixed $row ): mixed {
		$about = GroupRow::of( $this->groups, $row );

		return null === $about ? $classes : trim( "$classes " . ( $about->is_host() ? 'cwchoice-host' : 'cwchoice-part' ) );
	}

	public function remove_link( mixed $link, mixed $key ): mixed {
		$about = GroupRow::of( $this->groups, WC()->cart->get_cart_item( (string) $key ) );

		return null === $about || $about->group->can_remove( $about->path ) ? $link : '';
	}

	/** Without a field in the form, WooCommerce leaves the quantity of the row alone. */
	public function quantity( mixed $field, mixed $key, mixed $row ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$about = GroupRow::of( $this->groups, $row );

		return null === $about || $about->group->can_count( $about->path ) ? $field : '<span class="cwchoice-units">' . esc_html( number_format_i18n( (float) $row['quantity'] ) ) . '</span>';
	}

	public function controls( mixed $row ): void {
		$about = GroupRow::of( $this->groups, $row );

		if ( null !== $about ) {
			echo $this->text->controls( $about ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped there.
		}
	}

	/** WooCommerce says how to undo a removal, and nothing after it. The page would open without a word. */
	public function confirm_undo( mixed $key ): void {
		if ( isset( $_GET['undo_item'] ) && null !== GroupRow::of( $this->groups, WC()->cart->get_cart_item( (string) $key ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce checked it before it restored the item.
			wc_add_notice( esc_html__( 'It is back in your cart.', 'casoware-custom-choices' ) );
		}
	}

	public function evaluate(): void {
		if ( null !== WC()->cart ) {
			$this->groups->groups();
		}
	}

	public function enqueue(): void {
		// The blocks have a script of their own.
		if ( has_block( 'woocommerce/cart' ) || has_block( 'woocommerce/checkout' ) ) {
			return;
		}

		if ( ( ! is_cart() && ! is_checkout() ) || null === WC()->cart || array() === array_filter( WC()->cart->get_cart(), static fn( array $row ): bool => isset( $row['cwchoice'] ) ) ) {
			return;
		}

		$asset = require dirname( CWCHOICE_FILE ) . '/build/cart-classic.asset.php';

		wp_enqueue_style( self::HANDLE, plugins_url( 'build/style-cart-classic.css', CWCHOICE_FILE ), array(), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );

		if ( is_cart() ) {
			wp_enqueue_script( self::HANDLE, plugins_url( 'build/cart-classic.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		}
	}

	/** Whatever is in the cart now: it can change after the page was made, and the page can come from a cache. */
	public function prepare_mini_cart( string $html ): string {
		if ( ! wp_style_is( self::MINI_CART ) && ( $this->may_have_groups )() ) {
			wp_register_style( self::MINI_CART, false, array(), CWCHOICE_VERSION );
			wp_add_inline_style(
				self::MINI_CART,
				'.wc-block-mini-cart-items .wc-block-cart-items__row:has(.cwchoice-hidden) { display: none !important; }'
				. ' .wc-block-mini-cart-items .wc-block-cart-items__row:has(.cwchoice-part-of) .wc-block-cart-item__product { padding-inline-start: 1em !important; }'
				. ' .wc-block-mini-cart-items .wc-block-cart-items__row:has(.cwchoice-fixed) .wc-block-cart-item__remove-link { display: none !important; }'
				// Without an image, the block makes a link without an address of a product that has no page.
				. ' .wc-block-mini-cart-items a.wc-block-components-product-name[href=""] { pointer-events: none; text-decoration: none; }'
			);
			wp_enqueue_style( self::MINI_CART );

			$asset = require dirname( CWCHOICE_FILE ) . '/build/mini-cart.asset.php';
			wp_enqueue_script( self::MINI_CART, plugins_url( 'build/mini-cart.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		}

		return $html;
	}
}
