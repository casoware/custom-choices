<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\ProductIdentity;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Option;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan\ControlView;
use Casoware\CustomChoices\Engine\Selection;

/**
 * Whether anybody could buy a host with some definitions, whatever they choose. It judges products, prices, SKUs and
 * sales channels, and not the stock, which changes by itself.
 */
final readonly class HostCheck {
	/** The rest is up to the shopper or to the stock. */
	private const LASTING = array( IssueCode::IdCollision, IssueCode::ProductUnavailable, IssueCode::NotForSale, IssueCode::ComponentOnly, IssueCode::MissingSku, IssueCode::MissingPrice );

	public function __construct( private Evaluator $evaluator ) {}

	/**
	 * @param non-empty-list<Definition> $definitions In the order in which they apply.
	 * @param ShopView                   $view        With the host and every product that the definitions offer.
	 * @return list<Issue> Why nobody could; empty when somebody could.
	 */
	public function blocks( array $definitions, int $product_id, ?int $variation_id, ShopView $view ): array {
		$catalog   = $view->catalog;
		$host      = $catalog->product( $variation_id ?? $product_id );
		$revisions = implode( '+', array_map( static fn( Definition $definition ): string => $definition->key(), $definitions ) );
		$plan      = $this->evaluator->evaluate( $definitions, Selection::of( $product_id, $variation_id, array_filter( $host->attributes ?? array(), is_string( ... ) ), 1, $revisions, array(), array(), array() ), $catalog, $view->prices, Clock::now()->setTimezone( wp_timezone() ) );
		$issues    = array_values( array_filter( $plan->issues, static fn( Issue $issue ): bool => in_array( $issue->error, self::LASTING, true ) ) );

		if ( null !== $host && ProductType::Variable !== $host->type && null === $host->active_price ) {
			$issues[] = new Issue( IssueCode::MissingPrice, 'host' );
		}

		$required = array_column( array_filter( $plan->controls, static fn( ControlView $control ): bool => $control->visible && $control->enabled && $control->required ), 'path', 'path' );

		foreach ( $definitions as $definition ) {
			foreach ( $definition->nodes as $node ) {
				if ( isset( $required[ $node->id ] ) && ! self::is_answerable( $node, $catalog ) ) {
					$issues[] = new Issue( IssueCode::NoValidChoice, $node->id );
				}
			}
		}

		return array_values( array_unique( $issues, SORT_REGULAR ) );
	}

	/** Whether the store has what one answer to the question needs. */
	private static function is_answerable( Node $node, CatalogSnapshot $catalog ): bool {
		if ( $node instanceof ProductNode ) {
			$usable = array_filter( $node->products, static fn( ProductRef $product ): bool => self::is_usable( $product, $catalog ) );

			return count( $usable ) >= max( 1, $node instanceof SlotNode ? $node->select->min : 1 );
		}

		if ( ! $node instanceof FieldNode ) {
			return true;
		}

		$sets = $node->is_choice() ? array_map( static fn( Option $option ): array => $option->bindings, $node->visible_options() ) : array( $node->bindings );

		return array() !== array_filter( $sets, static fn( array $bindings ): bool => array() === array_filter( $bindings, static fn( Binding $binding ): bool => ! self::is_usable( $binding->product, $catalog ) ) );
	}

	private static function is_usable( ProductRef $reference, CatalogSnapshot $catalog ): bool {
		$product  = $catalog->product( $reference->concrete_id() );
		$identity = ( new IdentityResolver( $catalog ) )->resolve( '', $reference->product_id, $reference->variation_id, array(), $reference->attributes );
		$is_known = $identity instanceof ProductIdentity || array() === array_filter( $identity, static fn( Issue $issue ): bool => IssueCode::MissingAttribute !== $issue->error );

		return null !== $product && $is_known && null !== $product->active_price && $catalog->sells_as_component( $product );
	}
}
