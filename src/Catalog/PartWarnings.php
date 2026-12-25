<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Option;
use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Evaluation\PackagePlan;
use Casoware\CustomChoices\Storage\Database;

/**
 * What a definition does with products that its author may not expect: a package that weighs nothing for a carrier, and
 * parts whose options of another plugin nobody asks for. A shop can want both.
 *
 * It takes the same number of statements for one part as for hundreds. Of the hosts, it looks at the first ones, because
 * the editor asks after every change.
 */
final readonly class PartWarnings {
	private const HOSTS = 100;

	public function __construct( private Database $database, private SnapshotBuilder $catalog, private Targets $targets, private OtherOwners $owners ) {}

	/**
	 * @return list<Warning>
	 */
	public function of( Definition $definition ): array {
		return array( ...$this->weights( $definition ), ...$this->options( $definition ) );
	}

	/**
	 * Hosts that are shipped, and for which a carrier would get 0 grams or could get them.
	 *
	 * @return list<Warning>
	 */
	private function weights( Definition $definition ): array {
		$hosts = wc_shipping_enabled() ? $this->hosts( $definition ) : array();

		if ( array() === $hosts ) {
			return array();
		}

		$definitions = array_filter( $this->targets->for_hosts( $hosts, $definition ), is_array( ... ) );
		$parts       = ProductResolver::offered( array_merge( ...array_values( $definitions ) ) );
		$catalog     = $this->catalog->build( array_values( array_unique( array( ...array_keys( $hosts ), ...$parts ) ) ) )->catalog;
		$looked_at   = array();
		$found       = array();
		$weightless  = array();

		foreach ( $definitions as $id => $of_host ) {
			$host = $catalog->product( $id );

			if ( null === $host || ProductType::Variable === $host->type ) {
				continue;
			}

			$product_id                 = $host->parent_id ?? $id;
			$looked_at[ $product_id ][] = $id;
			$installed                  = self::installed( $catalog, $of_host );
			$without_weight             = array_filter( $installed, static fn( Product $part ): bool => self::grams( $part ) < 1 );
			$code                       = self::reason( $catalog, $host, $of_host, $installed, $without_weight );

			if ( null !== $code ) {
				$found[ $code ][ $product_id ][] = $id;
				$weightless[ $code ]             = ( $weightless[ $code ] ?? array() ) + ( 'no_weight_packed' === $code ? $without_weight : array() );
			}
		}

		$warnings = array();

		foreach ( $found as $code => $products ) {
			$names = array();

			foreach ( $products as $product_id => $ids ) {
				// The product stands for its variations when it is about all of them.
				array_push( $names, ...self::names( $catalog, count( $ids ) === count( $looked_at[ $product_id ] ) ? array( $product_id ) : $ids ) );
			}

			if ( array() !== $names ) {
				$warnings[] = new Warning( $code, $names, self::names( $catalog, array_keys( $weightless[ $code ] ) ) );
			}
		}

		return $warnings;
	}

	/**
	 * Why a carrier gets no weight, by the rules of PackagePlan. Null when it gets one, and when the host is not shipped:
	 * loose parts travel as the products that they are.
	 *
	 * @param list<Definition>    $definitions    Of the host.
	 * @param array<int, Product> $installed      See installed().
	 * @param array<int, Product> $without_weight Of these.
	 */
	private static function reason( CatalogSnapshot $catalog, Product $host, array $definitions, array $installed, array $without_weight ): ?string {
		$rule   = PackagePlan::rule( $definitions );
		$mode   = $rule->mode ?? PackageRule::HOST;
		$is_box = PackageRule::ASSEMBLED === $mode;

		// The parts of a virtual host travel by themselves, unless it is a container.
		if ( ( ! $is_box && PackageRule::HOST !== $mode ) || ( $host->virtual && ( ! $is_box || array() === $installed ) ) ) {
			return null;
		}

		if ( $is_box && 'fixed' === $rule?->weight ) {
			return null; // PublicationCheck::document() asks for more than 0.
		}

		if ( ! $is_box || 'tare_plus_parts' !== $rule?->weight ) {
			return match ( true ) {
				( $host->grams ?? 0 ) > 0 => null,
				array() === $installed    => 'no_weight',
				default                   => 'no_weight_with_parts',
			};
		}

		$has_weight = (int) $rule->tare_grams > 0 || self::always_adds_weight( $catalog, $definitions );

		// A virtual container without anything in it is not shipped.
		return $has_weight || ( $host->virtual && array() === $without_weight ) ? null : 'no_weight_packed';
	}

	/**
	 * Whether something with a weight is in every build. That a rule can hide it does not count: whoever writes such a rule
	 * puts something else in its place.
	 *
	 * @param list<Definition> $definitions
	 */
	private static function always_adds_weight( CatalogSnapshot $catalog, array $definitions ): bool {
		foreach ( $definitions as $definition ) {
			foreach ( $definition->nodes as $node ) {
				if ( $node->required && $node->visible && self::has_weight( $catalog, $node ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/** Whether every answer to the question puts something with a weight into the host. */
	private static function has_weight( CatalogSnapshot $catalog, Node $node ): bool {
		$weighs = static fn( ProductRef $product ): bool => self::grams( $catalog->product( $product->concrete_id() ) ) > 0;

		if ( $node instanceof ProductNode ) {
			return Fulfillment::Installed === $node->fulfillment && LinkMode::Linked === $node->link && array() === array_filter( $node->products, static fn( ProductRef $product ): bool => ! $weighs( $product ) );
		}

		$sets = $node instanceof FieldNode ? array( $node->bindings ) : array();
		$sets = $node instanceof FieldNode && $node->is_choice() ? array_map( static fn( Option $option ): array => $option->bindings, $node->visible_options() ) : $sets;

		return array() !== $sets && array() === array_filter( $sets, static fn( array $bindings ): bool => array() === array_filter( $bindings, static fn( Binding $binding ): bool => Fulfillment::Installed === $binding->fulfillment && $weighs( $binding->product ) ) );
	}

	/**
	 * Goods that the choices can put into the host.
	 *
	 * @param list<Definition> $definitions
	 * @return array<int, Product> By ID.
	 */
	private static function installed( CatalogSnapshot $catalog, array $definitions ): array {
		$found = array();

		foreach ( $definitions as $definition ) {
			foreach ( $definition->all_nodes() as $node ) {
				$products = $node instanceof ProductNode && Fulfillment::Installed === $node->fulfillment && LinkMode::Independent !== $node->link ? $node->products : array();

				foreach ( $node->binding_sets() as $bindings ) {
					foreach ( $bindings as $binding ) {
						if ( Fulfillment::Installed === $binding->fulfillment ) {
							$products[] = $binding->product;
						}
					}
				}

				foreach ( $products as $reference ) {
					$product = $catalog->product( $reference->concrete_id() );

					if ( null !== $product && ! $product->virtual ) {
						$found[ $product->id ] = $product;
					}
				}
			}
		}

		return $found;
	}

	/** What a unit of a part weighs in a package. */
	private static function grams( ?Product $part ): int {
		return null === $part || $part->virtual ? 0 : $part->grams ?? 0;
	}

	/**
	 * Parts for which another plugin has options of its own. The shopper is not asked for them, and they are not charged.
	 *
	 * @return list<Warning>
	 */
	private function options( Definition $definition ): array {
		$ids   = array_values( array_unique( array_column( ProductResolver::parts( array( $definition ) ), 0 ) ) );
		$owned = array() === $ids ? array() : $this->owners->charging_for( $ids );

		if ( array() === $owned ) {
			return array();
		}

		_prime_post_caches( $owned, false, false );
		$names = array_values( array_filter( array_map( static fn( int $id ): string => (string) get_post( $id )?->post_title, $owned ) ) );

		return array() === $names ? array() : array( new Warning( 'options_left_out', $names ) );
	}

	/**
	 * @return array<int, array{int, int|null}> Product and variation, by the ID of what is sold.
	 */
	private function hosts( Definition $definition ): array {
		$page  = ( new TargetsChange( $this->database, $definition->id, $definition ) )->page( 0, self::HOSTS );
		$found = array();

		foreach ( $page->hosts as $host ) {
			if ( ! isset( $host->after->revisions[ $definition->id ] ) ) {
				continue;
			}

			$ids = null === $host->variation_id ? $host->variation_ids : array( $host->variation_id );

			foreach ( array() === $ids ? array( null ) : $ids as $id ) {
				$found[ $id ?? $host->product_id ] = array( $host->product_id, $id );
			}
		}

		return $found;
	}

	/**
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private static function names( CatalogSnapshot $catalog, array $ids ): array {
		return array_values( array_filter( array_map( static fn( int $id ): string => $catalog->product( $id )->name ?? '', $ids ) ) );
	}
}
