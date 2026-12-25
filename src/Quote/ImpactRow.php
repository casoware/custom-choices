<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Issue;

/**
 * What a change does to one product, or to one of its variations when it does something else there.
 *
 * @phpstan-type PriceChange array{path: string, productId: int, variationId: int|null, name: string, change: 'added'|'removed'|'changed', before: int|null, after: int|null}
 */
final readonly class ImpactRow {
	/**
	 * @param string            $change `added` or `removed`: the definition comes to the host or goes from it. `kept`: it is
	 *                                  there before and after. `other`: only other definitions come or go.
	 * @param string            $before Revision set, such as `cable@7+gift@2`; empty without definitions.
	 * @param string            $after  The same after the change.
	 * @param list<PriceChange> $prices Only those that differ, in minor units; see PriceEntry for the path.
	 * @param list<Issue>       $issues Why nobody could buy the host after the change. Empty when somebody could.
	 * @param string|null       $sale   What happens to the sale of a host that has no choices after the change: `on_hold`
	 *                                  when it would lack a part and nobody can buy it, `without_parts` when it is sold
	 *                                  without the parts that it had to have. Null for anything else.
	 */
	public function __construct(
		public int $product_id,
		public ?int $variation_id,
		public string $name,
		public string $change,
		public string $before,
		public string $after,
		public array $prices,
		public array $issues,
		public ?string $sale,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'productId'   => $this->product_id,
			'variationId' => $this->variation_id,
			'name'        => $this->name,
			'change'      => $this->change,
			'before'      => $this->before,
			'after'       => $this->after,
			'prices'      => $this->prices,
			'issues'      => array_map( static fn( Issue $issue ): array => $issue->to_array(), $this->issues ),
			'sale'        => $this->sale,
		);
	}
}
