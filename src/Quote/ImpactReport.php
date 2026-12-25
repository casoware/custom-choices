<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\HostChange;
use Casoware\CustomChoices\Catalog\ProductResolver;
use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\TargetsChange;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\PriceEntry;
use Casoware\CustomChoices\Engine\PriceList;
use Casoware\CustomChoices\Engine\RequiredParts;
use Casoware\CustomChoices\Engine\ResolvedSet;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Revisions;

/**
 * What a change of one definition does to the products of the store, before anybody makes it. It writes nothing.
 *
 * The report comes in parts, each of them a request of its own, so its size does not matter. The prices are those
 * that the person who asks would pay.
 *
 * @phpstan-import-type PriceChange from ImpactRow
 */
final readonly class ImpactReport {
	public const PAGE = 100;

	private HostCheck $check;

	private Revisions $revisions;

	public function __construct( private Database $database, private SnapshotBuilder $catalog, Evaluator $evaluator ) {
		$this->check     = new HostCheck( $evaluator );
		$this->revisions = new Revisions( $database );
	}

	/**
	 * @param string          $id     Of the definition.
	 * @param Definition|null $after  As it would be in force: Definitions::upcoming() before publishing, an old revision
	 *                                before a rollback, the published one before it is resumed. Null before it is paused
	 *                                or moved to the trash.
	 * @param int             $cursor `next` of the part before, 0 for the first one.
	 * @param int             $limit  Products to look at. A product whose variations have different prices gives a row for each.
	 * @param string|null     $basis  Of the first part, null for that one.
	 * @throws Refused With stale_revision when a definition was published, paused or edited since the first part. The report then has to start again.
	 */
	public function page( string $id, ?Definition $after, int $cursor = 0, int $limit = self::PAGE, ?string $basis = null ): ImpactPage {
		$change = new TargetsChange( $this->database, $id, $after );

		if ( null !== $basis && $basis !== $change->basis ) {
			Refused::because( IssueCode::StaleRevision );
		}

		$page      = $change->page( $cursor, $limit );
		$documents = array( $this->documents( array_column( $page->hosts, 'before' ) ), array( $id => $after ) + $this->documents( array_column( $page->hosts, 'after' ), $id ) );
		$hosts     = array_merge( ...array_map( static fn( HostChange $host ): array => self::with_variations( $host, $documents ), $page->hosts ) );
		$offered   = ProductResolver::offered( array_values( array_filter( array_merge( array_values( $documents[0] ), array_values( $documents[1] ) ) ) ) );
		$view      = $this->catalog->build( array_values( array_unique( array_filter( array( ...array_column( $hosts, 'product_id' ), ...array_column( $hosts, 'variation_id' ), ...$offered ) ) ) ) );

		return new ImpactPage( array_map( fn( HostChange $host ): ImpactRow => $this->row( $id, $host, $documents, $view ), $hosts ), $page->next, $change->basis, $view->prices, 0 === $cursor && null !== $after ? $change->missing() : array() );
	}

	/**
	 * @param list<ResolvedSet> $sets
	 * @param string|null       $except A definition that is known already.
	 * @return array<string, Definition|null> Null for a damaged one.
	 */
	private function documents( array $sets, ?string $except = null ): array {
		return $this->revisions->documents( array_diff_key( array_merge( array(), ...array_column( $sets, 'revisions' ) ), null === $except ? array() : array( $except => true ) ) );
	}

	/**
	 * A row for each variation when prices depend on the one of the host.
	 *
	 * @param array{array<string, Definition|null>, array<string, Definition|null>} $documents
	 * @return list<HostChange>
	 */
	private static function with_variations( HostChange $host, array $documents ): array {
		$depends = array_filter(
			array( ...self::of_set( $host->before, $documents[0] ), ...self::of_set( $host->after, $documents[1] ) ),
			static fn( ?Definition $definition ): bool => null !== $definition && PriceList::depends_on_host( $definition )
		);

		if ( array() === $depends || array() === $host->variation_ids ) {
			return array( $host );
		}

		return array_map( static fn( int $variation_id ): HostChange => new HostChange( $host->product_id, $variation_id, $host->before, $host->after, array(), $host->was_on_hold, $host->is_on_hold ), $host->variation_ids );
	}

	/**
	 * @param array{array<string, Definition|null>, array<string, Definition|null>} $documents
	 */
	private function row( string $id, HostChange $host, array $documents, ShopView $view ): ImpactRow {
		$is_before = isset( $host->before->revisions[ $id ] );
		$is_after  = isset( $host->after->revisions[ $id ] );
		$product   = $view->catalog->product( $host->variation_id ?? $host->product_id );
		$prices    = new PriceList( $view->catalog, $product );

		return new ImpactRow(
			$host->product_id,
			$host->variation_id,
			$product->name ?? '',
			match ( true ) {
				$is_before && $is_after => 'kept',
				$is_after               => 'added',
				$is_before              => 'removed',
				default                 => 'other',
			},
			$host->before->key(),
			$host->after->key(),
			self::differences( $prices->of( self::readable( $host->before, $documents[0] ) ), $prices->of( self::readable( $host->after, $documents[1] ) ), $view->catalog ),
			$this->issues( $host, self::of_set( $host->after, $documents[1] ), $view ),
			match ( true ) {
				$host->is_on_hold                                                               => 'on_hold',
				array() !== $host->after->revisions || array() !== $host->after->issues         => null,
				$host->was_on_hold || RequiredParts::are_in( self::readable( $host->before, $documents[0] ) ) => 'without_parts',
				default                                                                         => null,
			}
		);
	}

	/**
	 * @param list<Definition|null> $definitions
	 * @return list<Issue>
	 */
	private function issues( HostChange $host, array $definitions, ShopView $view ): array {
		$readable = array_values( array_filter( $definitions ) );

		return match ( true ) {
			array() !== $host->after->issues  => $host->after->issues,
			$readable !== $definitions        => array( new Issue( IssueCode::ProductUnavailable, 'host' ) ),
			array() === $readable             => array(),
			default                           => $this->check->blocks( $readable, $host->product_id, $host->variation_id, $view ),
		};
	}

	/**
	 * @param array<string, PriceEntry> $before
	 * @param array<string, PriceEntry> $after
	 * @return list<PriceChange>
	 */
	private static function differences( array $before, array $after, CatalogSnapshot $catalog ): array {
		$found = array();

		foreach ( $before + $after as $key => $entry ) {
			$change = match ( true ) {
				! isset( $before[ $key ] )                          => 'added',
				! isset( $after[ $key ] )                           => 'removed',
				$before[ $key ]->amount !== $after[ $key ]->amount => 'changed',
				default                                             => null,
			};

			if ( null !== $change ) {
				$found[] = array(
					'path'        => $entry->path,
					'productId'   => $entry->product_id,
					'variationId' => $entry->variation_id,
					'name'        => $catalog->product( $entry->variation_id ?? $entry->product_id )->name ?? '',
					'change'      => $change,
					'before'      => ( $before[ $key ] ?? null )?->amount,
					'after'       => ( $after[ $key ] ?? null )?->amount,
				);
			}
		}

		return $found;
	}

	/**
	 * @param array<string, Definition|null> $documents
	 * @return list<Definition>
	 */
	private static function readable( ResolvedSet $set, array $documents ): array {
		return array_values( array_filter( self::of_set( $set, $documents ) ) );
	}

	/**
	 * @param array<string, Definition|null> $documents
	 * @return list<Definition|null>
	 */
	private static function of_set( ResolvedSet $set, array $documents ): array {
		return array_map( static fn( string $id ): ?Definition => $documents[ $id ] ?? null, array_keys( $set->revisions ) );
	}
}
