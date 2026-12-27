<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Evaluation;

use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\HostIncentive;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;

/**
 * One product that a group needs, before it is looked up in the catalog.
 */
final readonly class Occurrence {
	public const HOST = 'host';

	/**
	 * @param string                $path        Unique in the group and stable when the group is edited.
	 * @param string                $parent      Path of the line that this one belongs to; empty for the host.
	 * @param string                $node        ID of the node; empty for the host.
	 * @param string                $label       What the shopper calls it: label of the node.
	 * @param array<string, string> $given       Attributes that the shopper chose with the product.
	 * @param array<string, string> $fixed       Attributes that the merchant fixed.
	 * @param int                   $count       Units for the group, or for each host unit.
	 * @param bool                  $independent An ordinary retail row that does not depend on the host.
	 * @param bool                  $removable   Whether the group stays complete without it.
	 * @param HostIncentive|null    $incentive   What the host gets for this product.
	 * @param int|null              $entered     Minor units that the shopper entered, for the price mode `answer`.
	 * @param bool                  $optional    Whether the group stays complete without everything that was chosen with it.
	 * @param bool                  $as_item     See Plan\Line.
	 */
	public function __construct(
		public string $path,
		public string $parent,
		public string $node,
		public string $label,
		public int $product_id,
		public ?int $variation_id,
		public array $given,
		public array $fixed,
		public int $count,
		public bool $per_host,
		public PriceRule $price,
		public Fulfillment $fulfillment,
		public bool $independent = false,
		public bool $removable = false,
		public ?HostIncentive $incentive = null,
		public ?int $entered = null,
		public bool $optional = false,
		public bool $as_item = false,
	) {}

	/**
	 * @param int      $answer  Units that the shopper asked for, for a binding that counts per answer.
	 * @param int|null $entered Minor units that the shopper entered.
	 * @throws Overflow When the units are too many.
	 */
	public static function of_binding( Binding $binding, Control $control, int $answer = 1, ?int $entered = null ): self {
		return new self(
			$control->scope . $binding->role,
			$control->parent_path(),
			$control->node->id,
			$control->node->label,
			$binding->product->product_id,
			$binding->product->variation_id,
			array(),
			$binding->product->attributes,
			UnitBasis::Answer === $binding->per ? Money::multiply( $binding->count, $answer ) : $binding->count,
			UnitBasis::Host === $binding->per,
			$binding->price,
			$binding->fulfillment,
			entered: $entered,
			as_item: $control->node instanceof FieldNode && $control->node->as_items
		);
	}

	/**
	 * @throws Overflow When the units are too many.
	 */
	public function units( int $host_quantity ): int {
		return $this->per_host ? Money::multiply( $this->count, $host_quantity ) : $this->count;
	}
}
