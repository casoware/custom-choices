<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;

/**
 * Host products that a definition applies to. Several properties have to hold together.
 */
final readonly class Target {
	/**
	 * @param int|null $category Term ID. Products in a category below it count as well.
	 * @param int|null $tag      Term ID.
	 */
	public function __construct(
		public ?int $product_id = null,
		public ?int $variation_id = null,
		public ?int $category = null,
		public ?int $tag = null,
		public ?string $product_type = null,
		public bool $all = false,
	) {}

	public function names( HostProfile $host ): bool {
		return ( null === $this->product_id || $this->product_id === $host->product_id )
			&& ( null === $this->variation_id || $this->variation_id === $host->variation_id )
			&& ( null === $this->category || in_array( $this->category, $host->categories, true ) )
			&& ( null === $this->tag || in_array( $this->tag, $host->tags, true ) )
			&& ( null === $this->product_type || $this->product_type === $host->type );
	}

	/** Whether the IDs of the host are enough to say if it is meant. */
	public function needs_only_ids(): bool {
		return null === $this->category && null === $this->tag && null === $this->product_type;
	}

	/** As in the document. */
	public function to_data(): object {
		return (object) array_filter(
			array(
				'productId'   => $this->product_id,
				'variationId' => $this->variation_id,
				'category'    => $this->category,
				'tag'         => $this->tag,
				'productType' => $this->product_type,
				'all'         => $this->all ? true : null,
			),
			static fn( mixed $value ): bool => null !== $value
		);
	}
}
