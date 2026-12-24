<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductIdentity;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * What has to hold in the store before a definition is published: every host can be bought, and every product behind
 * a choice exists, is approved for its role and has a SKU and a price. Engine\Validation\Publication checks the rest.
 *
 * Stock is not part of it. It changes by the hour, and every quote looks at it.
 */
final readonly class PublicationCheck {
	/** Combinations of open attributes that are tried for one product. */
	private const MAX_ATTEMPTS = 100;

	private const HOST = 'host';

	public function __construct( private SnapshotBuilder $catalog ) {}

	/**
	 * The definition with the products and hosts that it names itself. The hosts of a target that names a category or
	 * another group of products go to hosts().
	 *
	 * @return list<ProductProblem> Empty when nothing speaks against publishing.
	 */
	public function check( Definition $definition ): array {
		$excluded = array_filter( array_map( self::named_host( ... ), $definition->exclude ) );
		$hosts    = array_diff( array_filter( array_map( self::named_host( ... ), $definition->include ) ), $excluded );

		return array( ...$this->hosts( array_values( $hosts ) ), ...$this->parts( $definition ) );
	}

	/**
	 * Products and variations that are to get choices. A variable product fits when at least one variation can be
	 * bought; variations that are not sold on their own do not count.
	 *
	 * @param list<int> $ids
	 * @return list<ProductProblem> With the path `host`.
	 */
	public function hosts( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		$parents    = $this->catalog->build( $ids )->catalog;
		$variations = array_merge( ...array_map( static fn( int $id ): array => array_keys( $parents->product( $id )->variations ?? array() ), $ids ) );
		$catalog    = array() === $variations ? $parents : $this->catalog->build( array( ...$ids, ...$variations ) )->catalog;
		$problems   = array();

		foreach ( $ids as $id ) {
			$product = $catalog->product( $id );

			if ( null === $product || ProductType::Other === $product->type || ! $catalog->is_enabled( $product ) ) {
				$problems[] = self::problem( IssueCode::ProductUnavailable, self::HOST, $id );
			} elseif ( ! $catalog->sells_standalone( $product ) ) {
				$problems[] = self::problem( $catalog->sells_as_component( $product ) ? IssueCode::ComponentOnly : IssueCode::NotForSale, self::HOST, $id );
			} else {
				array_push( $problems, ...self::sellable( $catalog, $product ) );
			}
		}

		return $problems;
	}

	/**
	 * Everything that an answer adds and everything that a shopper can choose.
	 *
	 * @return list<ProductProblem> With the role or the node as path.
	 */
	public function parts( Definition $definition ): array {
		$catalog  = $this->catalog->build( ProductResolver::offered( array( $definition ) ) )->catalog;
		$problems = array();

		foreach ( $definition->all_nodes() as $node ) {
			foreach ( $node->candidates() as $product ) {
				$problems[] = self::part( $catalog, $node->id, $product, $node instanceof ProductNode ? $node->link : LinkMode::Linked );
			}

			foreach ( $node->binding_sets() as $bindings ) {
				foreach ( $bindings as $binding ) {
					$problems[] = self::part( $catalog, $binding->role, $binding->product, LinkMode::Linked );
				}
			}
		}

		$found = array();

		foreach ( array_filter( $problems ) as $problem ) {
			// Several options can add the same product.
			$found[ "{$problem->issue->path} {$problem->issue->error->value} $problem->product_id" ] = $problem;
		}

		return array_values( $found );
	}

	private static function part( CatalogSnapshot $catalog, string $path, ProductRef $reference, LinkMode $link ): ?ProductProblem {
		$identity = self::identify( new IdentityResolver( $catalog ), $path, $reference );
		$product  = $catalog->product( $reference->concrete_id() );

		if ( $identity instanceof Issue || null === $product ) {
			return new ProductProblem( $identity instanceof Issue ? $identity : new Issue( IssueCode::ProductUnavailable, $path ), $reference->concrete_id() );
		}

		$error = match ( true ) {
			! $catalog->sells_as_component( $product )                                   => IssueCode::NotAComponent,
			LinkMode::Linked !== $link && ! $catalog->sells_standalone( $product )       => IssueCode::ComponentOnlyDetach,
			null === $product->active_price                                              => IssueCode::MissingPrice,
			default                                                                      => null,
		};

		return null === $error ? null : self::problem( $error, $path, $product->id );
	}

	/**
	 * Attributes that the shopper has yet to choose are tried until one combination is an exact product.
	 */
	private static function identify( IdentityResolver $resolver, string $path, ProductRef $reference ): ProductIdentity|Issue {
		$candidates = array( array() );
		$first      = null;

		for ( $attempt = 0; $attempt < self::MAX_ATTEMPTS && array() !== $candidates; $attempt++ ) {
			$given = array_pop( $candidates );
			$found = $resolver->resolve( $path, $reference->product_id, $reference->variation_id, $given, $reference->attributes );

			if ( $found instanceof ProductIdentity ) {
				return $found;
			}

			$open = $found[0];

			if ( IssueCode::MissingAttribute === $open->error && in_array( $open->attribute, $reference->ask, true ) ) {
				foreach ( array_reverse( $open->allowed ?? array() ) as $value ) {
					$candidates[] = array( (string) $open->attribute => (string) $value ) + $given;
				}
			} else {
				$first ??= $open;
			}
		}

		return $first ?? new Issue( IssueCode::ProductUnavailable, $path );
	}

	/**
	 * @param Product $product Enabled and sold on its own.
	 * @return list<ProductProblem>
	 */
	private static function sellable( CatalogSnapshot $catalog, Product $product ): array {
		$offered = array( $product );

		if ( ProductType::Variable === $product->type ) {
			$offered = array_filter( array_map( $catalog->product( ... ), array_keys( $product->variations ) ), static fn( ?Product $variation ): bool => null !== $variation && $catalog->is_enabled( $variation ) && $catalog->sells_standalone( $variation ) );
		}

		if ( array() === $offered ) {
			return array( self::problem( IssueCode::ProductUnavailable, self::HOST, $product->id ) );
		}

		// WooCommerce does not offer a variation without a price.
		$priced = array_filter( $offered, static fn( Product $one ): bool => null !== $one->active_price );

		if ( array() === $priced ) {
			return array( self::problem( IssueCode::MissingPrice, self::HOST, $product->id ) );
		}

		$unnamed = array_filter(
			$priced,
			static function ( Product $one ) use ( $catalog ): bool {
				$source = '' === $one->own_sku ? $catalog->parent_of( $one ) ?? $one : $one;

				return '' === $source->own_sku || ! $source->is_sku_unique;
			}
		);

		return array_values( array_map( static fn( Product $one ): ProductProblem => self::problem( IssueCode::MissingSku, self::HOST, $one->id ), $unnamed ) );
	}

	/** The product or variation of a target that names one. */
	private static function named_host( Target $target ): ?int {
		return $target->variation_id ?? $target->product_id;
	}

	private static function problem( IssueCode $error, string $path, int $product_id ): ProductProblem {
		return new ProductProblem( new Issue( $error, $path ), $product_id );
	}
}
