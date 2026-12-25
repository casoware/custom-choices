<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** A product or variation that only this plugin keeps from being bought on its own. */
final readonly class OpenProduct {
	/**
	 * @param string $sku    Empty without one.
	 * @param string $mode   As it is stored, such as `component_only`.
	 * @param string $status Of the post.
	 */
	public function __construct(
		public int $id,
		public string $name,
		public string $sku,
		public string $mode,
		public string $status,
	) {}
}
