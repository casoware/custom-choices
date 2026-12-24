<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\FoundAttribute;
use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ProductPage;
use Casoware\CustomChoices\Catalog\UsagePage;
use Casoware\CustomChoices\Catalog\UsedIn;
use Casoware\CustomChoices\Quote\PriceText;
use Casoware\CustomChoices\Quote\TargetText;
use stdClass;

/** What the routes for products say about them. */
final class ProductsView {
	/**
	 * @return list<array<string, mixed>>
	 */
	public static function items( ProductPage $page ): array {
		$images = array_values( array_unique( array_filter( array_column( $page->products, 'image_id' ) ) ) );

		if ( array() !== $images ) {
			_prime_post_caches( $images, false, true );
		}

		$text = new PriceText( wc_get_price_decimals() );

		return array_map( static fn( FoundProduct $product ): array => self::item( $product, $text ), $page->products );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function uses( UsagePage $page ): array {
		$text = new PriceText( wc_get_price_decimals() );

		return array_map(
			static fn( UsedIn $use ): array => DefinitionsView::head( $use->item->state ) + array(
				'editUrl'       => admin_url( 'admin.php?page=casoware-custom-choices&definition=' . rawurlencode( $use->item->state->stored->key ) ),
				'targets'       => array_map( static fn( stdClass $target ): string => TargetText::of( $target, $page->products, $page->terms ), $use->item->targets ),
				'attachments'   => array(
					'count' => $use->item->products,
					'more'  => $use->item->has_more,
				),
				'places'        => array_map( static fn( array $place ): array => self::place( $page, $text, ...$place ), $use->places ),
				'hasMorePlaces' => $use->has_more,
				'reachedBy'     => array_map(
					static fn( array $target ): array => array(
						'name'        => TargetText::of( $target[0], $page->products, $page->terms ),
						'target'      => $target[0],
						'inDraft'     => $target[1],
						'inPublished' => $target[2],
					),
					$use->targets
				),
			),
			$page->uses
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function item( FoundProduct $found, PriceText $text ): array {
		$product = $found->product;
		$edited  = $product->parent_id ?? $product->id;

		return array(
			'id'         => $product->id,
			'parentId'   => $product->parent_id ?? 0,
			'type'       => $product->type->value,
			'name'       => $found->name,
			'sku'        => $found->sku,
			'isOwnSku'   => '' !== $product->own_sku,
			'status'     => $found->status,
			'isHidden'   => $found->is_hidden,
			'isVirtual'  => $product->virtual,
			'price'      => null === $product->active_price ? null : array(
				'minor' => $product->active_price,
				'text'  => $text->write( $product->active_price ),
			),
			'stock'      => array(
				'ownerId'    => $product->stock_owner_id,
				'status'     => $product->stock_status->value,
				'quantity'   => $found->pool?->quantity,
				'backorders' => $found->pool?->backorders->value,
			),
			'mode'       => array(
				'own'              => $product->sales_mode?->value,
				'effective'        => $found->mode->value,
				'sellsAlone'       => in_array( $found->mode, $found->mode::STANDALONE, true ),
				'sellsAsComponent' => in_array( $found->mode, $found->mode::COMPONENT, true ),
			),
			'attributes' => array_map(
				static fn( FoundAttribute $attribute ): array => array(
					'axis'   => $attribute->axis,
					'name'   => $attribute->name,
					'value'  => $attribute->value,
					'isOpen' => $attribute->is_open,
					'values' => array_map(
						static fn( int|string $value, string $name ): array => array(
							'value' => (string) $value,
							'name'  => $name,
						),
						array_keys( $attribute->values ),
						$attribute->values
					),
				),
				$found->attributes
			),
			'image'      => 0 === $found->image_id ? '' : (string) wp_get_attachment_image_url( $found->image_id, 'woocommerce_gallery_thumbnail' ),
			'editUrl'    => admin_url( "post.php?post=$edited&action=edit" ),
			'problems'   => array_map(
				static fn( object $problem ): array => array(
					'error'   => $problem->value,
					'message' => 'missing_sku' === $problem->value ? self::sku_problem( $found->sku ) : DefinitionsText::issue( $problem->value ),
				),
				$found->problems
			),
		);
	}

	private static function sku_problem( string $sku ): string {
		return '' === $sku
			? __( 'The product has no SKU.', 'casoware-custom-choices' )
			: __( 'Another product has the same SKU.', 'casoware-custom-choices' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function place( UsagePage $page, PriceText $text, object $place, bool $in_draft, bool $in_published ): array {
		$id = $place->variation_id ?? $place->product_id;

		return array(
			'node'        => $place->node,
			'label'       => $place->label,
			'option'      => $place->option,
			'optionLabel' => $place->option_label,
			'role'        => $place->role,
			'productId'   => $place->product_id,
			'variationId' => $place->variation_id,
			'name'        => $page->products[ $id ] ?? TargetText::missing( $id ),
			'price'       => $place->price,
			'priceText'   => self::price( $place->price, $text ),
			'link'        => $place->link,
			'linkText'    => match ( $place->link ) {
				'linked'      => __( 'Belongs to the main product', 'casoware-custom-choices' ),
				'independent' => __( 'An item of its own', 'casoware-custom-choices' ),
				'shopper'     => __( 'The shopper decides whether it belongs to the main product', 'casoware-custom-choices' ),
				default       => '',
			},
			'inDraft'     => $in_draft,
			'inPublished' => $in_published,
		);
	}

	/** How a part is priced, in words. A draft can be without a price or an amount. */
	private static function price( ?stdClass $price, PriceText $text ): string {
		$amount  = is_int( $price->amount ?? null ) ? $text->write( $price->amount ) : '?';
		$percent = is_int( $price->bps ?? null ) ? rtrim( rtrim( number_format( $price->bps / 100, 2, '.', '' ), '0' ), '.' ) : '?';

		return match ( $price->mode ?? null ) {
			'catalog'        => __( 'Catalog price', 'casoware-custom-choices' ),
			'included'       => __( 'Included, no charge', 'casoware-custom-choices' ),
			/* translators: %s: an amount of money. */
			'fixed'          => sprintf( __( 'Fixed price %s', 'casoware-custom-choices' ), $amount ),
			/* translators: %s: an amount of money. */
			'amountOff'      => sprintf( __( '%s off', 'casoware-custom-choices' ), $amount ),
			/* translators: %s: a number. */
			'percentOff'     => sprintf( __( '%s%% off', 'casoware-custom-choices' ), $percent ),
			/* translators: %s: a number. */
			'percentPayable' => sprintf( __( '%s%% of its price', 'casoware-custom-choices' ), $percent ),
			/* translators: %s: a number. */
			'percentOfHost'  => sprintf( __( '%s%% of the price of the main product', 'casoware-custom-choices' ), $percent ),
			'answer'         => __( 'Amount that the shopper enters', 'casoware-custom-choices' ),
			default          => __( 'No price yet', 'casoware-custom-choices' ),
		};
	}
}
