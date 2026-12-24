<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use stdClass;

/** A product that a document offers or adds, with the place where it does. The document may be unfinished. */
final readonly class OutlinePlace {
	/**
	 * @param int|null      $variation_id Null when the whole product is meant.
	 * @param string        $node         ID of the field, slot or box.
	 * @param string        $option       ID of the option that adds the product, empty when the node does.
	 * @param string        $role         Of an added product, empty when the shopper picks it from the list of a slot or box.
	 * @param stdClass|null $price        With the properties of the document.
	 * @param string        $link         Of a slot or box, such as `linked`.
	 */
	private function __construct(
		public int $product_id,
		public ?int $variation_id,
		public string $node,
		public string $label,
		public string $option,
		public string $option_label,
		public string $role,
		public ?stdClass $price,
		public string $link,
	) {}

	/**
	 * @param stdClass $terms Holds the price, the role and the link: the product itself, or the node.
	 * @return self|null Null while no product is chosen.
	 */
	public static function of( stdClass $product, stdClass $node, ?stdClass $option, stdClass $terms ): ?self {
		if ( ! is_int( $product->productId ?? null ) ) {
			return null;
		}

		$price = ( $terms->price ?? null ) instanceof stdClass ? get_object_vars( $terms->price ) : null;

		if ( null !== $price ) {
			// Two documents that say the same can say it in another order.
			ksort( $price );
		}

		return new self(
			$product->productId,
			is_int( $product->variationId ?? null ) ? $product->variationId : null,
			self::text( $node->id ?? null ),
			self::text( $node->label ?? null ),
			self::text( $option->id ?? null ),
			self::text( $option->label ?? null ),
			self::text( $product->role ?? null ),
			null === $price ? null : (object) $price,
			self::text( $terms->link ?? null )
		);
	}

	private static function text( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}
}
