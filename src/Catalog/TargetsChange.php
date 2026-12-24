<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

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
	/** Changes when another definition is published or this one is edited. Pages with different ones do not fit together. */
	public string $basis;

	private Resolver $before;

	private Resolver $after;

	/** @var list<Target> Of the definition, as it is and as it will be. */
	private array $targets;

	/** @var array<int, true> Variations that any target names. */
	private array $variations;

	private TargetsHosts $hosts;

	/**
	 * @param string          $id         Of the definition.
	 * @param Definition|null $definition As it will be in force; null when it will not be.
	 */
	public function __construct( Database $database, private string $id, ?Definition $definition ) {
		$before = ( new References( $database ) )->in_force();
		$others = array_values( array_filter( $before, static fn( Scope $scope ): bool => $scope->id !== $id ) );
		$after  = null === $definition ? $others : array( ...$others, $definition->scope() );

		$this->hosts      = new TargetsHosts( $database );
		$this->before     = new Resolver( $before );
		$this->after      = new Resolver( $after );
		$this->targets    = self::targets_of( array_filter( array( ...$before, ...$after ), static fn( Scope $scope ): bool => $scope->id === $id ), array( 'include' ) );
		$this->variations = array_fill_keys( array_filter( array_column( self::targets_of( array( ...$before, ...$after ), array( 'include', 'exclude' ) ), 'variation_id' ) ), true );
		$this->basis      = Json::hash( array( $id, $definition?->content_hash(), array_map( static fn( Scope $scope ): string => $scope->to_json(), $before ) ) );
	}

	/**
	 * The hosts of a page. A product is one host; a variation is one of its own when targets that name it lead to
	 * something else than for the product. A page can be empty although there are more.
	 *
	 * @param int $after The last product of the page before, 0 for the first page.
	 * @param int $limit Products to look at.
	 */
	public function page( int $after, int $limit ): TargetsPage {
		$ids        = $this->hosts->page( $this->targets, $after, $limit );
		$profiles   = $this->hosts->profiles( $ids );
		$variations = $this->hosts->variations( $ids );
		$found      = array();

		foreach ( $profiles as $id => $profile ) {
			$own  = array();
			$like = array();
			$sets = array( $this->before->resolve( $profile ), $this->after->resolve( $profile ) );

			foreach ( $variations[ $id ] ?? array() as $variation_id ) {
				$host   = $profile->with_variation( $variation_id );
				$change = isset( $this->variations[ $variation_id ] ) ? new HostChange( $id, $variation_id, $this->before->resolve( $host ), $this->after->resolve( $host ) ) : null;

				if ( null === $change || $change->has( ...$sets ) ) {
					$like[] = $variation_id;
				} else {
					$own[] = $change;
				}
			}

			array_push( $found, ...array_filter( array( new HostChange( $id, null, ...$sets, variation_ids: $like ), ...$own ), fn( HostChange $change ): bool => $change->concerns( $this->id ) ) );
		}

		return new TargetsPage( $found, count( $ids ) < $limit ? null : (int) end( $ids ) );
	}

	/**
	 * Products and variations that the definition will name and that the store does not have.
	 *
	 * @return list<int>
	 */
	public function missing(): array {
		return $this->hosts->missing( $this->targets );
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
