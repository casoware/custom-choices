<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/**
 * What a definition has to have to do with the products of the store, in its draft or in its published revision. Null
 * asks for nothing.
 */
final readonly class LibraryFilters {
	/**
	 * @param int|null    $product   A target reaches the product or one of its variations, also through a category or the whole store.
	 * @param int|null    $variation A target reaches the variation.
	 * @param int|null    $category  A target or an exclusion names the category.
	 * @param int|null    $tag       A target or an exclusion names the tag.
	 * @param string|null $sku       SKU of a product or variation that is reached, offered or added.
	 * @param string|null $field     Part of the label or the ID of a node.
	 * @param int|null    $component Product or variation that is offered or added.
	 */
	public function __construct(
		public ?int $product = null,
		public ?int $variation = null,
		public ?int $category = null,
		public ?int $tag = null,
		public ?string $sku = null,
		public ?string $field = null,
		public ?int $component = null,
	) {}
}
