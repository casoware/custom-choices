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
		$found = $this->resolve( $product_id, array( $variation_id ) )[0];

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

		foreach ( $this->resolve( $product_id, array( null, ...$variation_ids ) ) as $definitions ) {
			foreach ( $definitions instanceof UnclearHost ? array() : $definitions as $definition ) {
				$found[ $definition->id ] = $definition;
			}
		}

		return array_values( $found );
	}

	/**
	 * @param non-empty-list<int|null> $variation_ids
	 * @return non-empty-list<list<Definition>|UnclearHost> For each variation.
	 */
	private function resolve( int $product_id, array $variation_ids ): array {
		$scopes    = $this->references->in_force( $product_id );
		$profile   = self::need_only_ids( $scopes ) ? new HostProfile( $product_id ) : $this->hosts->profiles( array( $product_id ) )[ $product_id ];
		$resolver  = new Resolver( $scopes );
		$sets      = array_map( static fn( ?int $variation_id ): ResolvedSet => $resolver->resolve( $profile->with_variation( $variation_id ) ), $variation_ids );
		$documents = $this->revisions->documents( array_merge( ...array_column( $sets, 'revisions' ) ) );

		return array_map( static fn( ResolvedSet $set ): array|UnclearHost => self::read( $product_id, $set, $documents ), $sets );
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
