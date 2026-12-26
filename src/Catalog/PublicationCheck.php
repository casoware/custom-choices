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
use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Revisions;
use Throwable;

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

	/** Why a host cannot be bought even without the definition. */
	private const NOT_SOLD_YET = array( IssueCode::ProductUnavailable, IssueCode::ComponentOnly, IssueCode::NotForSale, IssueCode::MissingPrice );

	/** Hosts of a page. Each needs its products and variations in memory. */
	private const PAGE = 100;

	private Targets $targets;

	private HostFacts $facts;

	public function __construct( private Database $database, private SnapshotBuilder $catalog, private RequiredChoices $choices, private OtherOwners $owners ) {
		$this->targets = new Targets( $database );
		$this->facts   = new HostFacts( $database, $owners );
	}

	/**
	 * What speaks against the document itself. The store has to know its shipping class.
	 *
	 * @param bool $is_new Whether it was never in force. What was can come back as it is, also without a weight.
	 * @return list<Issue>
	 */
	public static function document( Definition $definition, bool $is_new = true ): array {
		$issues  = ( new Publication() )->check( $definition );
		$package = $definition->package;
		$class   = $package?->shipping_class;

		if ( null !== $class && ! term_exists( $class, 'product_shipping_class' ) ) {
			$issues[] = new Issue( IssueCode::InvalidReference, 'package/shippingClass' );
		}

		// Carriers would get 0 grams. Packaging can weigh nothing, because the parts are added to it.
		if ( $is_new && PackageRule::ASSEMBLED === $package?->mode && 'fixed' === $package->weight && (int) $package->fixed_grams < 1 ) {
			$issues[] = new Issue( null === $package->fixed_grams ? IssueCode::MalformedInput : IssueCode::OutOfRange, 'package/fixedGrams' );
		}

		return $issues;
	}

	/**
	 * The definition with its products and all its hosts, however a target names them. The hosts come in pages; the
	 * products are in the first one.
	 *
	 * A product that the merchant names has to be for sale. A category or the whole store can contain parts and
	 * unfinished products, which nobody buys on their own anyway. Of such a host only that counts what keeps a product
	 * from being sold that is sold now.
	 *
	 * @param int  $after        `next` of the page before, 0 for the first page.
	 * @param bool $is_take_over Only for Publisher::take_over(). It asks owned() later, so that is left out. And a host
	 *                           that is not published counts as if it was: nobody looks at it again when it is.
	 */
	public function check( Definition $definition, int $after = 0, int $limit = self::PAGE, bool $is_take_over = false ): ProblemsPage {
		$page = ( new TargetsChange( $this->database, $definition->id, $definition ) )->page( $after, $limit );

		return new ProblemsPage( self::once( array( ...$this->on( $page, $definition, $is_take_over ), ...( 0 === $after ? $this->of( $definition ) : array() ) ) ), $page->next );
	}

	/**
	 * The definition and its products, without its hosts.
	 *
	 * @return list<ProductProblem>
	 */
	public function of( Definition $definition ): array {
		$missing = ( new TargetsHosts( $this->database ) )->missing( $definition->include );

		return self::once( array( ...array_map( static fn( int $id ): ProductProblem => self::problem( IssueCode::ProductUnavailable, self::HOST, $id ), $missing ), ...$this->parts( $definition ), ...$this->asking_parts( $definition ) ) );
	}

	/**
	 * The hosts of a page. See check().
	 *
	 * @param TargetsPage $page Of the change that puts the definition in force.
	 * @return list<ProductProblem>
	 */
	public function on( TargetsPage $page, Definition $definition, bool $is_take_over = false ): array {
		$hosts = array_filter( $page->hosts, static fn( HostChange $host ): bool => isset( $host->after->revisions[ $definition->id ] ) || array() !== $host->after->issues );
		$named = array_fill_keys( array_filter( array( ...array_column( $definition->include, 'product_id' ), ...array_column( $definition->include, 'variation_id' ) ) ), true );
		$own   = array();
		$ids   = array();

		foreach ( $hosts as $host ) {
			$ids[] = $host->variation_id ?? $host->product_id;
			$own  += array_fill_keys( array( end( $ids ), ...$host->variation_ids ), true );
		}

		$product_ids = array_values( array_unique( array_column( $hosts, 'product_id' ) ) );

		$problems = array_filter(
			$this->hosts( $ids, $definition, $is_take_over ? $product_ids : array() ),
			static fn( ProductProblem $problem ): bool => isset( $own[ $problem->product_id ] ) && ( isset( $named[ $problem->product_id ] ) || ! in_array( $problem->issue->error, self::NOT_SOLD_YET, true ) || $problem->is_unclear )
		);

		return self::once( array( ...array_values( $problems ), ...( $is_take_over ? array() : $this->conflicts_with_owners( $product_ids ) ), ...$this->needed_elsewhere( $product_ids, $definition ) ) );
	}

	/**
	 * A text for each product of a page that changes with everything that on() judges.
	 *
	 * @return array<int, string>
	 */
	public function facts( TargetsPage $page ): array {
		return $this->facts->of( $page );
	}

	/**
	 * Hosts for whose options another plugin charges, and nothing else that check() looks at.
	 *
	 * @param int $after `next` of the page before, 0 for the first page.
	 */
	public function owned( Definition $definition, int $after = 0, int $limit = self::PAGE ): ProblemsPage {
		$page  = ( new TargetsChange( $this->database, $definition->id, $definition ) )->page( $after, $limit );
		$hosts = array_filter( $page->hosts, static fn( HostChange $host ): bool => isset( $host->after->revisions[ $definition->id ] ) );

		return new ProblemsPage( $this->conflicts_with_owners( array_values( array_unique( array_column( $hosts, 'product_id' ) ) ) ), $page->next );
	}

	/**
	 * A shopper would see the options of both. That counts for every host, however the target names it and whether it is
	 * for sale yet: nobody looks at it again when it is.
	 *
	 * @param list<int> $product_ids
	 * @return list<ProductProblem>
	 */
	private function conflicts_with_owners( array $product_ids ): array {
		return array_map( static fn( int $id ): ProductProblem => self::problem( IssueCode::OwnerConflict, self::HOST, $id ), array() === $product_ids ? array() : $this->owners->charging_for( $product_ids ) );
	}

	/**
	 * Products and variations that are to get choices. A variable product fits when at least one variation can be
	 * bought; variations that are not sold on their own do not count.
	 *
	 * A product for which nobody can say which definitions apply cannot be bought either.
	 *
	 * @param list<int>       $ids
	 * @param Definition|null $upcoming What is about to be published. Its own damaged revision then does not count.
	 * @param list<int>       $as_published Products that count as published.
	 * @return list<ProductProblem> With the path `host`, or the definition that has to be corrected.
	 */
	public function hosts( array $ids, ?Definition $upcoming = null, array $as_published = array() ): array {
		if ( array() === $ids ) {
			return array();
		}

		$parents    = $this->catalog->build( $ids )->catalog;
		$variations = array_merge( ...array_map( static fn( int $id ): array => array_keys( $parents->product( $id )->variations ?? array() ), $ids ) );
		$catalog    = array() === $variations ? $parents : $this->catalog->build( array( ...$ids, ...$variations ) )->catalog;
		$catalog    = array() === $as_published ? $catalog : $catalog->with_published( $as_published );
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

		$hosts = array();

		foreach ( $ids as $id ) {
			$parent       = $catalog->product( $id )?->parent_id;
			$hosts[ $id ] = null === $parent ? array( $id, null ) : array( $parent, $id );
		}

		foreach ( $this->targets->for_hosts( $hosts, $upcoming ) as $id => $found ) {
			foreach ( $found instanceof UnclearHost ? $found->issues : array() as $issue ) {
				$problems[] = new ProductProblem( $issue, $id, true );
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
		return $this->parts_of( array( $definition ) )[0];
	}

	/**
	 * The same for many definitions. It takes as many statements as for one.
	 *
	 * @template K of array-key
	 * @param array<K, Definition> $definitions
	 * @return array<K, list<ProductProblem>> By the same key.
	 */
	public function parts_of( array $definitions ): array {
		$catalog = $this->catalog->build( ProductResolver::offered( array_values( $definitions ) ) )->catalog;

		return array_map( static fn( Definition $definition ): array => self::parts_in( $catalog, $definition ), $definitions );
	}

	/**
	 * @return list<ProductProblem>
	 */
	private static function parts_in( CatalogSnapshot $catalog, Definition $definition ): array {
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

		return self::once( $problems );
	}

	/**
	 * What the author should know, and what keeps nothing from being published.
	 *
	 * @return list<Warning>
	 */
	public function warnings( Definition $definition ): array {
		return array( ...( new PriceWarnings( $this->database ) )->of( $definition ), ...( new PartWarnings( $this->database, $this->catalog, $this->targets, $this->owners ) )->of( $definition ) );
	}

	/**
	 * Products that have required choices of their own, or of which nobody can say that they have none. The definition can
	 * neither offer nor add them: nobody is asked for these choices, and what they add would be missing in the order.
	 *
	 * @return list<ProductProblem> With the role or the node as path.
	 */
	private function asking_parts( Definition $definition ): array {
		$offered  = self::places( $definition );
		$answers  = array() === $offered ? array() : $this->choices->ask_as_parts( array_replace( ...array_column( array_values( $offered ), 1 ) ), $definition );
		$problems = array();

		foreach ( $offered as $path => list( $link, $products ) ) {
			foreach ( array_intersect_key( $answers, $products ) as $id => $answer ) {
				if ( false !== $answer ) {
					$problems[] = self::choices( (string) $path, $id, $link, true !== $answer );
				}
			}
		}

		return $problems;
	}

	/**
	 * Hosts that get required choices from the definition while another one in force offers or adds them. Those that already
	 * have some are not the fault of this definition, and neither are those that were unclear before and stay it.
	 *
	 * @param list<int> $product_ids
	 * @return list<ProductProblem> With the other definition and its role or node as path.
	 */
	private function needed_elsewhere( array $product_ids, Definition $definition ): array {
		$needing = array() === $product_ids ? array() : array_diff_key( array_replace( array(), ...( new PartsInForce( $this->database ) )->of( $product_ids ) ), array( $definition->id => true ) );
		$offered = array();

		foreach ( array_filter( ( new Revisions( $this->database ) )->documents( array_map( static fn( array $one ): int => $one[0], $needing ) ) ) as $key => $document ) {
			foreach ( self::places( $document ) as $path => list( $link, $products ) ) {
				$offered[] = array( (string) $key, (string) $path, $link, array_filter( $products, static fn( array $product ): bool => in_array( $product[0], $product_ids, true ) ) );
			}
		}

		$products = array() === $offered ? array() : array_replace( ...array_column( $offered, 3 ) );
		$asking   = array() === $products ? array() : array_filter( $this->choices->ask_as_parts( $products, $definition ), static fn( bool|Throwable $answer ): bool => false !== $answer );
		$before   = array() === $asking ? array() : $this->choices->ask_as_parts( array_intersect_key( $products, $asking ), null, true );
		$new      = array_filter( $asking, static fn( bool|Throwable $answer, int $id ): bool => false === $before[ $id ] || ( true === $answer && true !== $before[ $id ] ), ARRAY_FILTER_USE_BOTH );
		$problems = array();

		foreach ( $offered as list( $key, $path, $link, $products ) ) {
			foreach ( array_keys( array_intersect_key( $products, $new ) ) as $id ) {
				$problems[] = self::choices( "$key/$path", $id, $link, true !== $new[ $id ], '' === $needing[ $key ][1] ? $key : $needing[ $key ][1] );
			}
		}

		return $problems;
	}

	/**
	 * Everything that a definition offers or adds, by where it does.
	 *
	 * @return array<string, array{LinkMode, array<int, array{int, int|null}>}> Link, and product and variation by the ID
	 *                                                                           that is sold; by role or node.
	 */
	private static function places( Definition $definition ): array {
		$found = array();

		foreach ( $definition->all_nodes() as $node ) {
			if ( $node instanceof ProductNode ) {
				$found[ $node->id ] = array( $node->link, self::sold( $node->products ) );
			}

			foreach ( $node->binding_sets() as $bindings ) {
				// A role can return with another option.
				foreach ( $bindings as $binding ) {
					$found[ $binding->role ] = array( LinkMode::Linked, self::sold( array( $binding->product ) ) + ( $found[ $binding->role ][1] ?? array() ) );
				}
			}
		}

		return $found;
	}

	/**
	 * @param list<ProductRef> $products
	 * @return array<int, array{int, int|null}> Product and variation by the ID that is sold.
	 */
	private static function sold( array $products ): array {
		return array_column( array_map( static fn( ProductRef $product ): array => array( $product->concrete_id(), array( $product->product_id, $product->variation_id ) ), $products ), 1, 0 );
	}

	/**
	 * Several options can add the same product, and a product can be a host together with its variation.
	 *
	 * @param list<ProductProblem|null> $problems
	 * @return list<ProductProblem>
	 */
	private static function once( array $problems ): array {
		$found = array();

		foreach ( array_filter( $problems ) as $problem ) {
			$found[ "{$problem->issue->path} {$problem->issue->error->value} $problem->product_id" ] ??= $problem;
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
			// Where the shopper may decide, a component is sold with the host, and the evaluator refuses the other way.
			LinkMode::Independent === $link && ! $catalog->sells_standalone( $product )  => IssueCode::ComponentOnlyDetach,
			null === $product->active_price                                              => IssueCode::MissingPrice,
			default                                                                      => null,
		};

		return null === $error ? null : self::problem( $error, $path, $product->id );
	}

	/**
	 * Everything that keeps a product from being offered or added, for whoever looks for one. Empty exactly when parts()
	 * has nothing against it. A product with variations is only a place to find them, so its price and SKU do not count.
	 *
	 * @param CatalogSnapshot $catalog With the parent of a variation.
	 * @return list<IssueCode>
	 */
	public static function unfit_as_part( CatalogSnapshot $catalog, Product $product ): array {
		$parent    = $catalog->parent_of( $product );
		$source    = '' === $product->own_sku ? $parent ?? $product : $product;
		$is_family = ProductType::Variable === $product->type;
		$found     = array_keys(
			array_filter(
				array(
					IssueCode::ProductUnavailable->value => ProductType::Other === $product->type || ! $catalog->is_enabled( $product ) || ( $is_family && array() === $product->variations ),
					IssueCode::NotAComponent->value      => ! $catalog->sells_as_component( $product ),
					IssueCode::MissingPrice->value       => ! $is_family && null === $product->active_price,
					IssueCode::MissingSku->value         => ! $is_family && ( '' === $source->own_sku || ! $source->is_sku_unique ),
				)
			)
		);

		if ( array() === $found && ! $is_family ) {
			$settled = array_filter( $product->attributes, is_string( ... ) );
			$problem = self::part( $catalog, '', new ProductRef( $parent->id ?? $product->id, null === $parent ? null : $product->id, $settled, array_map( strval( ... ), array_keys( array_diff_key( $product->attributes, $settled ) ) ) ), LinkMode::Linked );

			// Such as a variation that the shop never finds, because another one has the same attributes.
			return null === $problem ? array() : array( $problem->issue->error );
		}

		return array_map( IssueCode::from( ... ), $found );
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

	/**
	 * @param string|null $needed_by Title of another definition that needs the product.
	 */
	private static function choices( string $path, int $product_id, LinkMode $link, bool $is_unclear, ?string $needed_by = null ): ProductProblem {
		return new ProductProblem( new Issue( LinkMode::Independent === $link ? IssueCode::ComponentOnlyDetach : IssueCode::RequiredChoices, $path ), $product_id, $is_unclear, ! $is_unclear, $needed_by );
	}

	private static function problem( IssueCode $error, string $path, int $product_id ): ProductProblem {
		return new ProductProblem( new Issue( $error, $path ), $product_id );
	}
}
