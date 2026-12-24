<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\ResolvedSet;
use Casoware\CustomChoices\Engine\Resolver;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Revisions;

/**
 * Which published definitions apply to a host.
 *
 * Every call reads the store again. The index tells which documents need not be read; the documents of the definitions
 * that apply are always read. When one of those is damaged, or nobody can say which definitions apply, the host is
 * refused and every other product is sold as usual.
 */
final readonly class Targets {
	private References $references;

	private Revisions $revisions;

	private TargetsHosts $hosts;

	public function __construct( Database $database ) {
		$this->references = new References( $database );
		$this->revisions  = new Revisions( $database );
		$this->hosts      = new TargetsHosts( $database );
	}

	/**
	 * @param int|null $variation_id Null while none is chosen; targets that name a variation then do not count.
	 * @return list<Definition> In the order in which they apply.
	 * @throws UnclearHost When it cannot be said what applies. The host may not be sold then.
	 */
	public function for_host( int $product_id, ?int $variation_id = null ): array {
		$found = $this->for_hosts( array( array( $product_id, $variation_id ) ) )[0];

		return $found instanceof UnclearHost ? throw $found : $found;
	}

	/**
	 * Every definition that applies to the product or to one of its variations. Those that cannot be said for are left out.
	 *
	 * @param list<int> $variation_ids Of the product.
	 * @return list<Definition>
	 */
	public function around( int $product_id, array $variation_ids ): array {
		$found = array();

		foreach ( $this->for_hosts( array_map( static fn( ?int $variation_id ): array => array( $product_id, $variation_id ), array( null, ...$variation_ids ) ) ) as $definitions ) {
			foreach ( $definitions instanceof UnclearHost ? array() : $definitions as $definition ) {
				$found[ $definition->id ] = $definition;
			}
		}

		return array_values( $found );
	}

	/**
	 * The same for many hosts. It takes as many statements as for one.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts    Product and variation.
	 * @param Definition|null                $upcoming Answer as if this one was in force, in place of the published
	 *                                                 definition with the same ID.
	 * @return array<K, list<Definition>|UnclearHost> By the same key. One host that is refused says nothing about the others.
	 */
	public function for_hosts( array $hosts, ?Definition $upcoming = null ): array {
		if ( array() === $hosts ) {
			return array();
		}

		$ids       = array_values( array_unique( array_column( $hosts, 0 ) ) );
		$scopes    = $this->references->in_force( ...$ids );
		$scopes    = null === $upcoming ? $scopes : array( ...array_values( array_filter( $scopes, static fn( Scope $scope ): bool => $scope->id !== $upcoming->id ) ), $upcoming->scope() );
		$resolver  = new Resolver( $scopes );
		$profiles  = self::need_only_ids( $scopes ) ? array() : $this->hosts->profiles( $ids );
		$sets      = array_map( static fn( array $host ): ResolvedSet => $resolver->resolve( ( $profiles[ $host[0] ] ?? new HostProfile( $host[0] ) )->with_variation( $host[1] ) ), $hosts );
		$known     = null === $upcoming ? array() : array( $upcoming->id => $upcoming );
		$documents = $known + $this->revisions->documents( array_diff_key( array_merge( ...array_column( $sets, 'revisions' ) ), $known ) );

		$found = array();

		foreach ( $sets as $key => $set ) {
			$found[ $key ] = self::read( $hosts[ $key ][0], $set, $documents );
		}

		return $found;
	}

	/**
	 * @param array<string, Definition|null> $documents
	 * @return list<Definition>|UnclearHost
	 */
	private static function read( int $product_id, ResolvedSet $set, array $documents ): array|UnclearHost {
		if ( array() !== $set->issues ) {
			return new UnclearHost( $set->issues, "The definitions of product $product_id cannot be put in order: " . implode( ', ', array_map( static fn( Issue $issue ): string => "{$issue->error->value} at {$issue->path}", $set->issues ) ) . '.' );
		}

		$found = array();

		foreach ( $set->revisions as $id => $revision ) {
			$found[] = $documents[ $id ] ?? null;

			if ( null === end( $found ) ) {
				return new UnclearHost( array( new Issue( IssueCode::ProductUnavailable, 'host' ) ), "Revision $revision of the definition $id is damaged, and it applies to product $product_id. Publish it again or roll it back." );
			}
		}

		return $found;
	}

	/**
	 * @param list<Scope> $scopes
	 */
	private static function need_only_ids( array $scopes ): bool {
		foreach ( $scopes as $scope ) {
			foreach ( array( ...$scope->include, ...$scope->exclude ) as $target ) {
				if ( ! $target->needs_only_ids() ) {
					return false;
				}
			}
		}

		return true;
	}
}
