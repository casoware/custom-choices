<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

/** A row of a group that the cart calculates another amount for than its plan has. Before coupons. */
final readonly class ProjectionDifference {
	/**
	 * @param string $path     Of the row in its group.
	 * @param int    $id       Of the product or variation.
	 * @param string $expected In the currency of the shop, as a decimal number.
	 * @param string $found    The same, as WooCommerce has it now.
	 */
	public function __construct(
		public string $path,
		public int $id,
		public string $expected,
		public string $found,
	) {}

	/** For the log. It names no person and no answer. */
	public function text(): string {
		return "line \"$this->path\" (product $this->id): expected $this->expected, found $this->found";
	}
}
