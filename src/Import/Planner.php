<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ProductQuery;
use Casoware\CustomChoices\Catalog\ProductSearch;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use stdClass;
use WC_Product;

/** Compares a source with the store and with the decisions of the reviewer. It only reads. */
final readonly class Planner {
	/** Suggestions for one option. */
	private const CANDIDATES = 3;

	/** Values of an attribute that a problem names. */
	private const MOST_VALUES = 5;

	private ProductSearch $products;

	private SnapshotBuilder $catalog;

	private PriceComparison $prices;

	private StoreReader $store;

	public function __construct( private Database $database, private Definitions $definitions ) {
		$this->products = new ProductSearch( $database );
		$this->catalog  = new SnapshotBuilder( $database );
		$this->prices   = new PriceComparison( new Evaluator() );
		$this->store    = new StoreReader( $database );
	}

	/**
	 * @param array<int, array<array-key, array<int, Decision>>> $mappings By host, field ID and option index.
	 * @param string                                          $scope    See ImportPlan::SCOPES.
	 */
	public function plan( Source $source, array $mappings, string $scope ): ImportPlan {
		$ids      = array_keys( $source->hosts );
		$globals  = GlobalGroups::read( $this->database );
		$applying = $globals->applying_to( array_map( static fn( SourceHost $host ): bool => $host->excludes_global, $source->hosts ) );
		$found    = $this->found( $ids );
		$stored   = Source::STORE === $source->format ? $source->hosts : $this->store->hosts( $ids );
		$rows     = $this->store->rows( $ids, StoreReader::GROUPS );
		$parts    = $this->found( self::part_ids( $source, $mappings ) );
		$parts   += $this->found( self::variations( $parts ) );
		$families = array_map(
			static fn( FoundProduct $product ): Family => new Family( $product, array_values( array_intersect_key( $parts, $product->product->variations ) ) ),
			array_filter( $parts, static fn( FoundProduct $product ): bool => ProductType::Variable === $product->product->type )
		);
		$views    = $this->catalog->build( array( ...$ids, ...self::variations( $found ), ...array_keys( $parts ) ) );
		$guesses  = array();
		$hosts    = array();
		$shop     = array(
			'currency'    => $views->prices->currency,
			'decimals'    => $views->prices->decimals,
			'taxIncluded' => $views->prices->tax_included,
		);

		foreach ( $source->hosts as $id => $host ) {
			$facts      = $found[ $id ] ?? null;
			$global_ids = $applying[ $id ];
			$problems   = array( ...$host->problems, ...self::host_problems( $host, $facts, $stored[ $id ] ?? null ) );
			$mapping    = array();
			$used       = array();
			$document   = null;
			$prices     = new HostPrices();

			if ( array() !== $global_ids ) {
				$problems[] = new Problem( IssueCode::OwnerConflict, (string) $id, 'global_group', is_blocking: false );
			}

			if ( null !== $facts && PlannedHost::is_importable( $facts->status ) ) {
				$mapping  = self::current( $host, $mappings[ $id ] ?? array() );
				$used     = array_intersect_key( $parts, array_flip( self::parts_of( $mapping ) ) );
				$problems = array( ...$problems, ...self::mapping_problems( $host, $mapping, $parts, $views->catalog ) );

				if ( ! self::is_blocked( $problems ) ) {
					$document = DocumentBuilder::build( $host, $mapping, $views->prices->decimals, $used );
					$checked  = self::definition( $document, $id );

					if ( $checked instanceof Definition ) {
						$prices = $this->prices->compare( $checked, $host, $views->catalog, self::old_prices( $facts ), $mapping, $views->prices );

						if ( $prices->unknown > 0 ) {
							$problems[] = new Problem( IssueCode::UnsupportedPriceType, (string) $id, 'price_unknown' );
						}

						if ( count( $prices->differences ) > $prices->unknown ) {
							$problems[] = new Problem( IssueCode::UnsupportedPriceType, (string) $id, 'price_differs' );
						} elseif ( 0 === $prices->cases ) {
							$problems[] = new Problem( IssueCode::ProductUnavailable, (string) $id, 'nothing_to_compare' );
						} elseif ( $prices->is_incomplete() && 0 === $prices->unknown ) {
							$problems[] = new Problem( IssueCode::LimitExceeded, (string) $id, 'incomplete', is_blocking: false );
						}
					} else {
						$problems = array( ...$problems, ...array_map( static fn( Issue $issue ): Problem => Problem::of_issue( $issue, $id, DocumentBuilder::origins( $host, $mapping ) ), $checked ) );
					}
				}

				foreach ( self::undecided( $host, $mapping ) as $label ) {
					$guesses[ $label ] ??= $this->candidates( $label );
				}
			}

			$state   = null !== $facts && ! PlannedHost::is_importable( $facts->status ) ? PlannedHost::REPORT_ONLY : ( self::is_blocked( $problems ) ? PlannedHost::BLOCKED : PlannedHost::MAPPED );
			$hosts[] = new PlannedHost(
				$host,
				$facts,
				isset( $rows[ $id ] ) ? hash( 'sha256', implode( "\0", array_column( $rows[ $id ][ StoreReader::GROUPS ], 'text' ) ) ) : null,
				$mapping,
				$used,
				array_map( static fn( array $some ): array => array_values( array_filter( $some, static fn( FoundProduct $product ): bool => $id !== $product->product->id ) ), array_intersect_key( $guesses, array_flip( self::undecided( $host, $mapping ) ) ) ),
				PlannedHost::MAPPED === $state ? $document : null,
				$this->definitions->find( DocumentBuilder::key( $id ) ),
				$global_ids,
				$shop + array( 'scope' => $scope ),
				$state,
				$problems,
				$prices,
				array_intersect_key( $families, array_flip( array_filter( array_map( static fn( Decision $decision ): ?int => $decision->part_id(), array_merge( ...array_values( $mapping ) ) ) ) ) )
			);
		}

		return new ImportPlan( $source->format, $source->name, $source->digest, $shop, $scope, $globals->count(), $hosts, $source->total );
	}

	/**
	 * The definition for its host. A list of issues when it cannot be published.
	 *
	 * @return Definition|non-empty-list<Issue>
	 */
	private static function definition( stdClass $document, int $host_id ): Definition|array {
		$copy           = DocumentBuilder::with_host( $document, $host_id );
		$copy->revision = 1;

		try {
			$definition = Definition::from_data( $copy );
		} catch ( InvalidInput $error ) {
			return $error->issues;
		}

		$issues = ( new Publication() )->check( $definition );

		return array() === $issues ? $definition : $issues;
	}

	/**
	 * @return list<Problem>
	 */
	private static function host_problems( SourceHost $host, ?FoundProduct $facts, ?SourceHost $stored ): array {
		$reasons = array(
			array( null === $facts, IssueCode::ProductUnavailable, 'not_in_store' ),
			array( null !== $facts && ! in_array( $facts->product->type, array( ProductType::Simple, ProductType::Variable ), true ), IssueCode::UnsupportedField, 'product_type' ),
			array( null !== $facts && '' !== $host->sku && $host->sku !== $facts->product->own_sku, IssueCode::SourceChanged, 'other_sku' ),
			// The store is what charges today. A file that says something else describes another day.
			array( null !== $stored && ( $stored->content_digest !== $host->content_digest || $stored->excludes_global !== $host->excludes_global ), IssueCode::SourceChanged, 'store_differs' ),
		);

		return array_values( array_map( static fn( array $reason ): Problem => new Problem( $reason[1], (string) $host->id, $reason[2], row: $host->row ), array_filter( $reasons, static fn( array $reason ): bool => $reason[0] ) ) );
	}

	/**
	 * The decisions that are about an option of today: at the same place and with the same label.
	 *
	 * @param array<array-key, array<int, Decision>> $mapping
	 * @return array<array-key, array<int, Decision>>
	 */
	private static function current( SourceHost $host, array $mapping ): array {
		$found = array();

		foreach ( $host->groups as $group ) {
			foreach ( $group->options as $option ) {
				$decision = $mapping[ $group->field_id ][ $option->index ] ?? null;
				$label    = $decision?->label;

				if ( null !== $decision && $label === $option->label ) {
					$found[ $group->field_id ][ $option->index ] = $decision;
				}
			}
		}

		return $found;
	}

	/**
	 * @param array<array-key, array<int, Decision>> $mapping
	 * @param array<int, FoundProduct>            $parts
	 * @return list<Problem>
	 */
	private static function mapping_problems( SourceHost $host, array $mapping, array $parts, CatalogSnapshot $catalog ): array {
		$problems = array();

		foreach ( $host->groups as $group ) {
			$found = array();

			foreach ( $group->options as $option ) {
				$decision = $mapping[ $group->field_id ][ $option->index ] ?? null;
				$sold     = $decision?->part_ids() ?? array();

				foreach ( array() === $sold ? array( 0 ) : $sold as $id ) {
					$part   = $parts[ $id ] ?? null;
					$reason = self::refusal( $host->id, $option, $decision, $part );

					if ( 'part_missing' === $reason ) {
						$problems[] = new Problem( IssueCode::UnmappedComponent, $group->key, $reason, 'options', options: array( $option->index ), number: $id );
					} elseif ( null !== $reason ) {
						$found[ $reason ][ $option->index ] = $option->index;
					} elseif ( null !== $part && array() === $part->problems ) {
						array_push( $problems, ...self::taken_values( $group, $option, $part, $sold, $catalog ) );
					} elseif ( null !== $part ) {
						// It can be repaired until the switch, which checks it again.
						foreach ( $part->problems as $code ) {
							$problems[] = new Problem( $code, $group->key, 'part_not_ready', options: array( $option->index ), is_blocking: false, number: $id );
						}
					}
				}
			}

			foreach ( $found as $reason => $indexes ) {
				$problems[] = new Problem( IssueCode::UnmappedComponent, $group->key, $reason, 'options', options: array_values( $indexes ) );
			}
		}

		return $problems;
	}

	/**
	 * Values that the parent of a variation has and that the shopper cannot choose, because another variation has them.
	 *
	 * @param list<int> $sold Variations that the option offers. A shopper who wants the value of another one can take that.
	 * @return list<Problem> One for each of the other variations.
	 */
	private static function taken_values( SourceGroup $group, SourceOption $option, FoundProduct $part, array $sold, CatalogSnapshot $catalog ): array {
		$names    = array_column( $part->attributes, 'values', 'axis' );
		$problems = array();

		foreach ( array_diff_key( OpenChoices::of( $part->product, $catalog )->others, array_flip( $sold ) ) as $id => $taken ) {
			$words      = array_map( static fn( array $values ): string => implode( ' + ', array_map( static fn( string $axis, string $value ): string => (string) ( $names[ $axis ][ $value ] ?? $value ), array_keys( $values ), $values ) ), $taken );
			$problems[] = new Problem( IssueCode::VariationMismatch, $group->key, 'open_value_taken', implode( ', ', array_slice( $words, 0, self::MOST_VALUES ) ) . ( count( $words ) > self::MOST_VALUES ? ' …' : '' ), options: array( $option->index ), is_blocking: false, number: $id );
		}

		return $problems;
	}

	/** Why an option cannot be imported with this decision. */
	private static function refusal( int $host_id, SourceOption $option, ?Decision $decision, ?FoundProduct $part ): ?string {
		return match ( true ) {
			null === $decision && ! $option->is_visible                                                       => null,
			null === $decision                                                                                => $option->is_paid() ? 'paid_without_part' : 'undecided',
			Decision::PART !== $decision->use                                                                 => $option->is_paid() && $option->is_visible ? 'paid_without_part' : null,
			null === $part || ( null === $decision->variation_id && array() === $decision->variations ? null : $decision->product_id ) !== $part->product->parent_id => 'part_missing',
			in_array( $host_id, array( $part->product->id, $part->product->parent_id ), true )                => 'part_is_host',
			ProductType::Variable === $part->product->type                                                    => 'part_needs_variation',
			ProductType::Other === $part->product->type                                                       => 'part_type',
			default                                                                                           => null,
		};
	}

	/**
	 * Labels of paid options for which a product has to be found.
	 *
	 * @param array<array-key, array<int, Decision>> $mapping
	 * @return list<string>
	 */
	private static function undecided( SourceHost $host, array $mapping ): array {
		$labels = array();

		foreach ( $host->groups as $group ) {
			foreach ( $group->options as $option ) {
				if ( $option->is_paid() && $option->is_visible && ! isset( $mapping[ $group->field_id ][ $option->index ] ) ) {
					$labels[] = $option->label;
				}
			}
		}

		return array_values( array_unique( $labels ) );
	}

	/**
	 * Products whose name or SKU has the words of the label. A similar name proves nothing.
	 *
	 * @return list<FoundProduct>
	 */
	private function candidates( string $label ): array {
		$words = DocumentBuilder::plain( $label );

		return '' === $words ? array() : array_values( array_filter( $this->products->page( new ProductQuery( search: $words, per_page: self::CANDIDATES ) )->products, static fn( FoundProduct $found ): bool => in_array( $found->product->type, array( ProductType::Simple, ProductType::Variation ), true ) ) );
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, FoundProduct> By ID.
	 */
	private function found( array $ids ): array {
		$found = array() === $ids ? array() : $this->products->page( new ProductQuery( ids: $ids, per_page: count( $ids ) ) )->products;

		return array_combine( array_map( static fn( FoundProduct $product ): int => $product->product->id, $found ), $found );
	}

	/**
	 * @param array<int, FoundProduct> $found
	 * @return list<int>
	 */
	private static function variations( array $found ): array {
		return array_merge( ...array_values( array_map( static fn( FoundProduct $product ): array => array_keys( $product->product->variations ), $found ) ) );
	}

	/**
	 * @param array<int, array<array-key, array<int, Decision>>> $mappings
	 * @return list<int>
	 */
	private static function part_ids( Source $source, array $mappings ): array {
		$decisions = array_merge( ...array_merge( ...array_map( array_values( ... ), array_values( array_intersect_key( $mappings, $source->hosts ) ) ) ) );

		// Of a product with variations itself, too.
		return array_values( array_unique( array_merge( ...array_map( static fn( Decision $decision ): array => null === $decision->part_id() ? array() : array( $decision->part_id(), ...$decision->part_ids() ), $decisions ) ) ) );
	}

	/**
	 * @param array<array-key, array<int, Decision>> $mapping
	 * @return list<int>
	 */
	private static function parts_of( array $mapping ): array {
		$ids = array_values( array_unique( array_merge( ...array_map( static fn( Decision $decision ): array => $decision->part_ids(), array_merge( ...array_values( $mapping ) ) ) ) ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * What WooCommerce charges for the host, or for each of its variations, without any option.
	 *
	 * @return array<int, string>
	 */
	private static function old_prices( FoundProduct $facts ): array {
		$prices = array();

		foreach ( ProductType::Variable === $facts->product->type ? array_keys( $facts->product->variations ) : array( $facts->product->id ) as $id ) {
			$product = wc_get_product( $id );
			/** @var mixed $price Text, but extensions filter it. */
			$price         = $product instanceof WC_Product ? $product->get_price() : '';
			$prices[ $id ] = is_float( $price ) ? sprintf( '%.6F', $price ) : ( is_scalar( $price ) ? trim( (string) $price ) : '' );
		}

		return $prices;
	}

	/**
	 * @param list<Problem> $problems
	 */
	private static function is_blocked( array $problems ): bool {
		return array() !== array_filter( $problems, static fn( Problem $problem ): bool => $problem->is_blocking );
	}
}
