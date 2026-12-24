<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use WC_Admin_Meta_Boxes;
use WC_Product;
use WC_Product_Variation;
use WP_Post;

/**
 * The field "Sales channels" of products and variations, in the product form and in the bulk edit of the product list.
 *
 * WooCommerce saves the forms: it has checked its nonce and the right to edit the product before it calls anything here.
 * Without the field in the request nothing changes, and a value that nobody may choose is refused.
 */
final class ProductModes {
	private const FIELD = 'cwchoice_sales_mode';

	private const VARIATION_FIELD = 'variable_cwchoice_sales_mode';

	private const BULK_FIELD = 'cwchoice_bulk_sales_mode';

	/** In the bulk edit an empty value means no change. */
	private const FOLLOW = 'follow';

	/** For a stored value that is no text at all. */
	private const UNREADABLE = '?';

	public function register(): void {
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( $this, 'save_variation' ), 10, 2 );
		add_action( 'woocommerce_product_bulk_edit_end', array( $this, 'render_bulk' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'save_bulk' ) );
	}

	public static function render( int $product_id ): void {
		$stored = self::stored( $product_id );

		woocommerce_wp_select(
			array(
				'id'          => self::FIELD,
				'label'       => __( 'Sales channels', 'casoware-custom-choices' ),
				'value'       => $stored,
				'options'     => self::options( __( 'Follow WooCommerce', 'casoware-custom-choices' ), $stored ),
				'desc_tip'    => true,
				'description' => __( 'Where the product is sold: on its own, as a part of other products, in both ways or not at all. Without a choice here it is sold as always, and is not approved as a part. A product that is not sold on its own is hidden in the shop.', 'casoware-custom-choices' ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $data Of the variation.
	 */
	public function render_variation( int $index, array $data, WP_Post $variation ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$stored = self::stored( $variation->ID );

		woocommerce_wp_select(
			array(
				'id'            => self::VARIATION_FIELD . $index,
				'name'          => self::VARIATION_FIELD . "[$index]",
				'label'         => __( 'Sales channels', 'casoware-custom-choices' ),
				'value'         => $stored,
				'options'       => self::options( __( 'Same as the product', 'casoware-custom-choices' ), $stored ),
				'desc_tip'      => true,
				'description'   => __( 'Where this variation is sold. It can close a channel that the product has open, and never open one that the product has closed.', 'casoware-custom-choices' ),
				'wrapper_class' => 'form-row form-row-full',
			)
		);
	}

	public function save( WC_Product $product ): void {
		$this->change( $product, self::posted( self::FIELD ), $product->get_id() );
	}

	public function save_variation( WC_Product_Variation $variation, int $index ): void {
		$this->change( $variation, self::posted( self::VARIATION_FIELD, $index ), $variation->get_parent_id() );
	}

	public function render_bulk(): void {
		$options = array( '' => __( '— No change —', 'casoware-custom-choices' ) );

		foreach ( self::options( __( 'Follow WooCommerce', 'casoware-custom-choices' ), '' ) as $value => $label ) {
			$options[ '' === $value ? self::FOLLOW : $value ] = $label;
		}

		printf( '<label><span class="title">%s</span><span class="input-text-wrap"><select name="%s">', esc_html__( 'Sales channels', 'casoware-custom-choices' ), esc_attr( self::BULK_FIELD ) );

		foreach ( $options as $value => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $value ), esc_html( $label ) );
		}

		echo '</select></span></label>';
	}

	/** WooCommerce has stored the product already. */
	public function save_bulk( WC_Product $product ): void {
		$value = self::posted( self::BULK_FIELD );

		if ( null !== $value && '' !== $value && $this->change( $product, self::FOLLOW === $value ? '' : $value, $product->get_id() ) ) {
			$product->save();
		}
	}

	/**
	 * @param string|null $value   Null without the field.
	 * @param int         $edited  The product that the user has to be allowed to edit.
	 * @return bool Whether the product has to be stored.
	 */
	private function change( WC_Product $product, ?string $value, int $edited ): bool {
		$stored = self::text( $product->get_meta( SalesModes::META, true, 'edit' ) );

		if ( null === $value || $value === $stored || ! current_user_can( 'edit_product', $edited ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
			return false;
		}

		if ( '' === $value ) {
			$product->delete_meta_data( SalesModes::META );
		} elseif ( null !== SalesMode::tryFrom( $value ) ) {
			$product->update_meta_data( SalesModes::META, $value );
		} else {
			WC_Admin_Meta_Boxes::add_error( __( 'The sales channels were not changed: the chosen value does not exist.', 'casoware-custom-choices' ) );

			return false;
		}

		return true;
	}

	/**
	 * @return array<string, string> Labels by value. What is stored is always one of them, so that saving the form changes nothing.
	 */
	private static function options( string $none, string $stored ): array {
		$options = array( '' => $none );

		foreach ( SalesMode::cases() as $mode ) {
			$options[ $mode->value ] = self::label( $mode );
		}

		return $options + array(
			/* translators: %s: a word that is stored and means nothing. */
			$stored => sprintf( __( 'Unknown value "%s", which counts as Disabled', 'casoware-custom-choices' ), $stored ),
		);
	}

	private static function label( SalesMode $mode ): string {
		return match ( $mode ) {
			SalesMode::Retail        => __( 'Retail only', 'casoware-custom-choices' ),
			SalesMode::Both          => __( 'Both: also allow in configurations', 'casoware-custom-choices' ),
			SalesMode::ComponentOnly => __( 'Component only', 'casoware-custom-choices' ),
			SalesMode::Disabled      => __( 'Disabled', 'casoware-custom-choices' ),
		};
	}

	private static function stored( int $id ): string {
		return self::text( get_post_meta( $id, SalesModes::META, true ) );
	}

	private static function text( mixed $stored ): string {
		return is_scalar( $stored ) ? (string) $stored : self::UNREADABLE;
	}

	/** @param int|null $index Of a variation in the form. */
	private static function posted( string $field, ?int $index = null ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- WooCommerce has verified it, and only known values are used.
		$value = $_REQUEST[ $field ] ?? null;
		$value = null === $index ? $value : ( is_array( $value ) ? $value[ $index ] ?? null : null );
		// phpcs:enable

		return is_string( $value ) ? wp_unslash( $value ) : null;
	}
}
