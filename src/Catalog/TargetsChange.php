<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Resolver;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\References;

/**
 * For which hosts something changes when one definition is published, taken out of force, or put in force again. The
 * hosts come in pages, so that a definition for the whole store needs no more memory than one for a product.
 */
final readonly class TargetsChange {
	/** Variations on a page. One product with more of them has a page of its own. */
	private const MAX_VARIATIONS = 500;

	/** Changes when another definition is published or this one is edited. Pages with different ones do not fit together. */
	public string $basis;

	/** @var list<Scope> Of every definition in force. */
	private array $before;

	/** @var list<Scope> */
	private array $after;

	/** @var list<Scope> Of the definitions that keep hosts from being sold while nothing else applies, see References::look(). */
	private array $held_before;

	/** @var list<Scope> */
	private array $held_after;

	/** @var list<Target> Of the definition, as it is and as it will be. */
	private array $targets;

	/** @var array<int, true> Variations that any target names. */
	private array $variations;

	private TargetsHosts $hosts;

	/**
	 * @param string          $id         Of the definition.
	 * @param Definition|null $definition As it will be in force; null when it will not be.
	 */
	public function __construct( Database $database, private string $id, private ?Definition $definition ) {
		$index  = new References( $database );
		$known  = $index->look();
		$before = $known['in_force'];
		$held   = $known['on_hold'];
		$is_own = static fn( Scope $scope ): bool => $scope->id === $id;
		$others = array_values( array_filter( $before, static fn( Scope $scope ): bool => ! $is_own( $scope ) ) );
		$after  = null === $definition ? $others : array( ...$others, $definition->scope() );
		$own    = array( ...array_filter( $before, $is_own ), ...array_filter( $held, $is_own ) );
		$stay   = null === $definition ? array_filter( $own, static fn( Scope $scope ): bool => $index->holds( $id, $scope->revision ) ) : array();

		$this->hosts       = new TargetsHosts( $database );
		$this->before      = $before;
		$this->after       = $after;
		$this->held_before = $held;
		$this->held_after  = array( ...array_filter( $held, static fn( Scope $scope ): bool => ! $is_own( $scope ) ), ...$stay );
		$this->targets     = self::targets_of( array( ...$own, ...array_filter( $after, $is_own ) ), array( 'include' ) );
		$this->variations  = array_fill_keys( array_filter( array_column( self::targets_of( array( ...$before, ...$after, ...$held ), array( 'include', 'exclude' ) ), 'variation_id' ) ), true );
		$this->basis       = Json::hash( array( $id, $definition?->content_hash(), self::sorted( array_map( static fn( Scope $scope ): string => $scope->to_json(), array( ...$before, ...$held ) ) ) ) );
	}

	/**
	 * The hosts of a page. A product is one host; a variation is one of its own when targets that name it lead to
	 * something else than for the product. A page can be empty although there are more.
	 *
	 * @param int      $after The last product of the page before, 0 for the first page.
	 * @param int      $limit Products to look at. Products with many variations are fewer.
	 * @param int|null $until The last product to look at. Null for no limit.
	 */
	public function page( int $after, int $limit, ?int $until = null, int $max_variations = self::MAX_VARIATIONS ): TargetsPage {
		$ids        = $this->hosts->page( $this->targets, $after, $limit, $until );
		$is_last    = count( $ids ) < $limit;
		$variations = $this->hosts->variations( $ids );
		$fitting    = self::fitting( $ids, $variations, $max_variations );
		$is_last    = $is_last && $fitting === $ids;
		$ids        = $fitting;
		$variations = array_intersect_key( $variations, array_fill_keys( $ids, true ) );
		$profiles   = $this->hosts->profiles( $ids );
		$before     = new Resolver( self::near( $this->before, $ids, $variations ) );
		$after      = new Resolver( self::near( $this->after, $ids, $variations ) );
		$held       = array( self::near( $this->held_before, $ids, $variations ), self::near( $this->held_after, $ids, $variations ) );
		$found      = array();

		foreach ( $profiles as $id => $profile ) {
			$own  = array();
			$like = array();
			$main = self::change( $profile, $before, $after, $held );

			foreach ( $variations[ $id ] ?? array() as $variation_id ) {
				$change = isset( $this->variations[ $variation_id ] ) ? self::change( $profile->with_variation( $variation_id ), $before, $after, $held ) : null;

				if ( null === $change || $change->is_like( $main ) ) {
					$like[] = $variation_id;
				} else {
					$own[] = $change;
				}
			}

			array_push( $found, ...array_filter( array( new HostChange( $id, null, $main->before, $main->after, $like, $main->was_on_hold, $main->is_on_hold ), ...$own ), fn( HostChange $change ): bool => $change->concerns( $this->id ) ) );
		}

		return new TargetsPage( $found, $is_last ? null : (int) end( $ids ) );
	}

	/**
	 * @param array{list<Scope>, list<Scope>} $held Before and after.
	 */
	private static function change( HostProfile $host, Resolver $before, Resolver $after, array $held ): HostChange {
		$sets  = array( $before->resolve( $host ), $after->resolve( $host ) );
		$holds = static fn( int $side ): bool => array() === $sets[ $side ]->revisions && array() === $sets[ $side ]->issues && array() !== Targets::holding( $held[ $side ], $host );

		return new HostChange( $host->product_id, $host->variation_id, $sets[0], $sets[1], array(), $holds( 0 ), $holds( 1 ) );
	}

	/**
	 * How many products have been looked at, and how many there are.
	 *
	 * @param int|null $until `next` of the last page, null when it was the last one.
	 * @return array{int, int}
	 */
	public function progress( ?int $until ): array {
		return $this->hosts->progress( $this->targets, $until );
	}

	/**
	 * The first products that have no more than so many variations together, and at least one product.
	 *
	 * @param list<int>             $ids
	 * @param array<int, list<int>> $variations By product.
	 * @return list<int>
	 */
	private static function fitting( array $ids, array $variations, int $max ): array {
		$count = 0;

		foreach ( $ids as $index => $id ) {
			$count += count( $variations[ $id ] ?? array() );

			if ( $index > 0 && $count > $max ) {
				return array_slice( $ids, 0, $index );
			}
		}

		return $ids;
	}

	/**
	 * The scopes without the targets that name other products or variations. Otherwise a definition that names 5,000
	 * variations would be compared with each of them 5,000 times.
	 *
	 * @param list<Scope>           $scopes
	 * @param list<int>             $ids
	 * @param array<int, list<int>> $variations By product.
	 * @return list<Scope>
	 */
	private static function near( array $scopes, array $ids, array $variations ): array {
		$products   = array_fill_keys( $ids, true );
		$variations = array_fill_keys( array_merge( ...array_values( $variations ) ), true );
		$is_near    = static fn( Target $target ): bool => ( null === $target->product_id || isset( $products[ $target->product_id ] ) ) && ( null === $target->variation_id || isset( $variations[ $target->variation_id ] ) );
		$found      = array();

		foreach ( $scopes as $scope ) {
			$include = array_values( array_filter( $scope->include, $is_near ) );

			if ( array() !== $include ) {
				$found[] = new Scope( $scope->id, $scope->revision, $scope->priority, $include, array_values( array_filter( $scope->exclude, $is_near ) ), $scope->replaces );
			}
		}

		return $found;
	}

	/**
	 * Products and variations that the definition will name and that the store does not have.
	 *
	 * @return list<int>
	 */
	public function missing(): array {
		return $this->hosts->missing( $this->definition->include ?? array() );
	}

	/**
	 * @param list<string> $texts
	 * @return list<string> In an order that does not depend on the database.
	 */
	private static function sorted( array $texts ): array {
		sort( $texts, SORT_STRING );

		return $texts;
	}

	/**
	 * @param array<int, Scope> $scopes
	 * @param list<string>      $sides `include`, `exclude`.
	 * @return list<Target>
	 */
	private static function targets_of( array $scopes, array $sides ): array {
		$targets = array();

		foreach ( $scopes as $scope ) {
			foreach ( $sides as $side ) {
				array_push( $targets, ...$scope->{$side} );
			}
		}

		return $targets;
	}
}
