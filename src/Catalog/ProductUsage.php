<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\DocumentOutline;
use Casoware\CustomChoices\Storage\LibraryQuery;
use Casoware\CustomChoices\Storage\OutlinePlace;
use Casoware\CustomChoices\Storage\Revisions;
use stdClass;

/**
 * Where a product is used: the definitions that offer or add it, and those that give it choices. Drafts and paused
 * definitions count, those in the trash do not.
 */
final readonly class ProductUsage {
	/** Places of one definition. A long list of variations can be offered in every slot. */
	private const MAX_PLACES = 50;

	private LibrarySearch $library;

	private Revisions $revisions;

	private TargetsHosts $hosts;

	public function __construct( Database $database ) {
		$this->library   = new LibrarySearch( $database );
		$this->revisions = new Revisions( $database );
		$this->hosts     = new TargetsHosts( $database );
	}

	/**
	 * Definitions in which the product is a part. A variation also counts where its whole product is meant, and a
	 * product where one of its variations is.
	 *
	 * @param int                   $id     Of a product or variation.
	 * @param DefinitionStatus|null $status Null for every one that is not in the trash.
	 */
	public function as_component( int $id, int $page, int $per_page, ?DefinitionStatus $status = null ): UsagePage {
		$parent = self::parent_of( $id );

		return $this->page(
			new LibraryQuery( $status, '', 'title', false, $page, $per_page ),
			new LibraryFilters( component: $id ),
			static fn( DocumentOutline $outline ): array => LibrarySearch::places( $outline, $id, $parent ),
			static fn(): array => array()
		);
	}

	/**
	 * Definitions whose targets reach the product, or at least one of its variations.
	 *
	 * @param int                   $id     Of a product or variation.
	 * @param DefinitionStatus|null $status Null for every one that is not in the trash.
	 */
	public function as_host( int $id, int $page, int $per_page, ?DefinitionStatus $status = null ): UsagePage {
		$parent = self::parent_of( $id );
		$hosts  = $this->hosts->family( $parent ?? $id, null === $parent ? null : $id );

		return $this->page(
			new LibraryQuery( $status, '', 'title', false, $page, $per_page ),
			null === $parent ? new LibraryFilters( product: $id ) : new LibraryFilters( variation: $id ),
			static fn(): array => array(),
			static fn( DocumentOutline $outline ): array => self::reaching( $outline, $hosts )
		);
	}

	/**
	 * @param callable(DocumentOutline): list<OutlinePlace> $places
	 * @param callable(DocumentOutline): list<stdClass>     $targets
	 */
	private function page( LibraryQuery $query, LibraryFilters $filters, callable $places, callable $targets ): UsagePage {
		$found     = $this->library->page( $query, $filters );
		$published = array();

		foreach ( $found->items as $item ) {
			$published[ $item->state->stored->key ] = $item->state->stored->published_revision;
		}

		$texts    = $this->revisions->texts( array_filter( $published, is_int( ... ) ) );
		$uses     = array();
		$products = array();
		$terms    = array();

		foreach ( $found->items as $item ) {
			$text     = $texts[ $item->state->stored->key ]['document'] ?? null;
			$outlines = array( $item->draft, null === $text ? null : DocumentOutline::of( (string) $text ) );
			$here     = self::merge( ...array_map( static fn( ?DocumentOutline $outline ): array => null === $outline ? array() : $places( $outline ), $outlines ) );
			$reached  = self::merge( ...array_map( static fn( ?DocumentOutline $outline ): array => null === $outline ? array() : $targets( $outline ), $outlines ) );
			$hosts    = $outlines[1]->include ?? array();
			$uses[]   = new UsedIn( $item, array_slice( $here, 0, self::MAX_PLACES ), count( $here ) > self::MAX_PLACES, $reached, $hosts );

			foreach ( array_slice( $here, 0, self::MAX_PLACES ) as $place ) {
				$products[] = $place[0]->variation_id ?? $place[0]->product_id;
			}

			foreach ( array( ...$hosts, ...array_column( $reached, 0 ) ) as $target ) {
				array_push( $products, $target->productId ?? null, $target->variationId ?? null );
				array_push( $terms, $target->category ?? null, $target->tag ?? null );
			}
		}

		return new UsagePage( $uses, $found->total, $this->library->product_names( $products ), $this->library->term_names( $terms ) );
	}

	/**
	 * What two documents say, each thing once.
	 *
	 * @template T of object
	 * @param list<T> $draft
	 * @param list<T> $published
	 * @return list<array{T, bool, bool}>
	 */
	private static function merge( array $draft, array $published ): array {
		$found = array();

		foreach ( array( $draft, $published ) as $index => $things ) {
			foreach ( $things as $thing ) {
				$key                         = (string) wp_json_encode( $thing );
				$found[ $key ]             ??= array( $thing, false, false );
				$found[ $key ][ $index + 1 ] = true;
			}
		}

		return array_values( $found );
	}

	/**
	 * The targets that name one of the hosts, unless an exclusion takes it out.
	 *
	 * @param non-empty-list<HostProfile> $hosts
	 * @return list<stdClass> As in the document.
	 */
	private static function reaching( DocumentOutline $outline, array $hosts ): array {
		$scope = $outline->scope;
		$hosts = array_filter( $hosts, static fn( HostProfile $host ): bool => null !== $scope?->width( $host ) );
		$found = array_filter( $scope->include ?? array(), static fn( Target $target ): bool => array() !== array_filter( $hosts, $target->names( ... ) ) );

		return array_values( array_map( static fn( Target $target ): stdClass => (object) get_object_vars( $target->to_data() ), $found ) );
	}

	/** @return int|null Null for a product that is no variation. */
	private static function parent_of( int $id ): ?int {
		return 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : null;
	}
}
