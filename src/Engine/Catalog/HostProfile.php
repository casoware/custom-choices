<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

/** What targets can ask about a host. */
final readonly class HostProfile {
	/**
	 * @param int|null    $variation_id Null while none is chosen; targets that name a variation then do not apply.
	 * @param string|null $type         Such as `simple` or `variable`.
	 * @param list<int>   $categories   The categories of the product and every category above them.
	 * @param list<int>   $tags
	 */
	public function __construct(
		public int $product_id,
		public ?int $variation_id = null,
		public ?string $type = null,
		public array $categories = array(),
		public array $tags = array(),
	) {}

	/** The same product with a variation chosen. A variation has the categories, tags and type of its product. */
	public function with_variation( ?int $variation_id ): self {
		return new self( $this->product_id, $variation_id, $this->type, $this->categories, $this->tags );
	}
}
