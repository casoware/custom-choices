<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\HostIncentive;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Evaluation\UnitPrice;

/**
 * Every price that definitions ask at one host, whatever a shopper chooses and whether a rule hides it or not. For
 * comparisons; what a build costs is up to the evaluator.
 */
final readonly class PriceList {
	/**
	 * @param CatalogSnapshot $catalog With every product that the definitions offer.
	 * @param Product|null    $host    Null for one without a price of its own, such as a variable product.
	 */
	public function __construct( private CatalogSnapshot $catalog, private ?Product $host ) {}

	/** Whether a price depends on the one of the host, so that each of its variations can have another one. */
	public static function depends_on_host( Definition $definition ): bool {
		return array() !== self::host_bases( $definition );
	}

	/**
	 * @return list<PriceBasis> Which prices of the host others depend on.
	 */
	public static function host_bases( Definition $definition ): array {
		$bases = array();

		foreach ( $definition->all_nodes() as $node ) {
			foreach ( self::rules( $node ) as $rule ) {
				if ( PriceMode::PercentOfHost === $rule->mode ) {
					$bases[] = $rule->basis;
				}
			}

			if ( $node instanceof SlotNode && null !== $node->incentive ) {
				$bases[] = PriceBasis::Active;
			}
		}

		return $bases;
	}

	/**
	 * @param list<Definition> $definitions
	 * @return array<string, PriceEntry> The key is the same in another revision.
	 */
	public function of( array $definitions ): array {
		$found = array();

		foreach ( $definitions as $definition ) {
			foreach ( $definition->all_nodes() as $node ) {
				foreach ( $this->entries( $node ) as $entry ) {
					$found[ $entry->path . '#' . ( $entry->variation_id ?? $entry->product_id ) ] = $entry;
				}
			}
		}

		return $found;
	}

	/**
	 * @return list<PriceRule>
	 */
	private static function rules( Node $node ): array {
		return $node instanceof ProductNode ? array( $node->price ) : array_map( static fn( Binding $binding ): PriceRule => $binding->price, array_values( array_merge( ...$node->binding_sets() ) ) );
	}

	/**
	 * @return list<PriceEntry>
	 */
	private function entries( Node $node ): array {
		if ( $node instanceof ProductNode ) {
			// Bought beside the host, a product has its ordinary price.
			$rule    = LinkMode::Independent === $node->link ? new PriceRule( PriceMode::Catalog, null, PriceBasis::Active, null, false ) : $node->price;
			$entries = array_map( fn( ProductRef $product ): PriceEntry => $this->entry( $node->id, $product, $rule ), $node->products );

			if ( $node instanceof SlotNode && null !== $node->incentive && null !== $this->host && LinkMode::Independent !== $node->link ) {
				$entries[] = new PriceEntry( "{$node->id}/host", $this->host->parent_id ?? $this->host->id, null === $this->host->parent_id ? null : $this->host->id, $this->host_amount( $this->host, $node->incentive ) );
			}

			return $entries;
		}

		$entries = array();

		if ( $node instanceof FieldNode ) {
			foreach ( $node->bindings as $binding ) {
				$entries[] = $this->entry( "{$node->id}/{$binding->role}", $binding->product, $binding->price );
			}

			foreach ( $node->options as $option ) {
				foreach ( $option->bindings as $binding ) {
					$entries[] = $this->entry( "{$node->id}/{$option->id}/{$binding->role}", $binding->product, $binding->price );
				}
			}
		}

		return $entries;
	}

	private function entry( string $path, ProductRef $reference, PriceRule $rule ): PriceEntry {
		$product = $this->catalog->product( $reference->concrete_id() );

		try {
			$amount = null === $product ? null : UnitPrice::of( $rule, $product, $this->host )?->round();
		} catch ( Overflow ) {
			$amount = null;
		}

		return new PriceEntry( $path, $reference->product_id, $reference->variation_id, $amount );
	}

	private function host_amount( Product $host, HostIncentive $incentive ): ?int {
		if ( null === $host->active_price ) {
			return null;
		}

		try {
			$price  = Fraction::of( $host->active_price );
			$saving = null === $incentive->percent_off ? Fraction::of( $incentive->amount_off ?? 0 ) : $price->share( $incentive->percent_off );

			return $price->minus( $saving )->at_least( Fraction::of( 0 ) )->round();
		} catch ( Overflow ) {
			return null;
		}
	}
}
