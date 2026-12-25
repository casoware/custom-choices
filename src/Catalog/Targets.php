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
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Repair;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Storage\Transaction;

/**
 * Which published definitions apply to a host.
 *
 * Every call reads the store again, except shown() and around(). The index tells which documents need not be read; the documents of the definitions
 * that apply are always read. When one of those is damaged, or nobody can say which definitions apply, the host is
 * refused and every other product is sold as usual. So is a host without any published definition that would lack a part
 * because its own one is paused or in the trash.
 */
final class Targets {
	/** Answers that are kept at most, besides those of the last question. */
	private const MOST = 500;

	private readonly References $references;

	private readonly Revisions $revisions;

	private readonly TargetsHosts $hosts;

	/** @var array<string, list<Definition>|UnclearHost> By product and variation. See shown(). */
	private array $kept = array();

	/** What the kept answers depend on. */
	private string $basis = '';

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
	 * Every definition that applies to the product or to one of its variations, as shown() knows them. Those that cannot
	 * be said for are left out.
	 *
	 * @param list<int> $variation_ids Of the product.
	 * @return list<Definition>
	 */
	public function around( int $product_id, array $variation_ids ): array {
		$found = array();

		foreach ( $this->shown( array_map( static fn( ?int $variation_id ): array => array( $product_id, $variation_id ), array( null, ...$variation_ids ) ) ) as $definitions ) {
			foreach ( $definitions instanceof UnclearHost ? array() : $definitions as $definition ) {
				$found[ $definition->id ] = $definition;
			}
		}

		return array_values( $found );
	}

	/** A text that is another one after this request has changed a definition, a product or a term. */
	public static function basis(): string {
		return implode( ' ', array( get_current_blog_id(), Definitions::changes(), wp_cache_get_last_changed( 'posts' ), wp_cache_get_last_changed( 'terms' ) ) );
	}

	/**
	 * The same as for_hosts() for what a page shows: each host is looked up once per request, and again after this
	 * request has changed a definition, a product or a term. Nothing may be sold because of it, since another request
	 * can have published in the meantime.
	 *
	 * @template K of array-key
	 * @param array<K, array{int, int|null}> $hosts  Product and variation.
	 * @param bool                           $is_new Read the store now, and keep that.
	 * @return array<K, list<Definition>|UnclearHost> By the same key.
	 */
	public function shown( array $hosts, bool $is_new = false ): array {
		$basis = self::basis();

		if ( $basis !== $this->basis ) {
			$this->kept  = array();
			$this->basis = $basis;
		}

		$names = array_map( static fn( array $host ): string => "{$host[0]} {$host[1]}", $hosts );
		$known = $is_new ? array() : array_intersect_key( $this->kept, array_flip( $names ) );
		$found = $this->for_hosts( array_filter( $hosts, static fn( int|string $key ): bool => ! isset( $known[ $names[ $key ] ] ), ARRAY_FILTER_USE_KEY ) );
		$fresh = array();

		foreach ( $found as $key => $answer ) {
			$fresh[ $names[ $key ] ] = $answer;
		}

		// What a transaction has written can still be taken back.
		if ( array() !== $fresh && ! Transaction::is_open() ) {
			$this->kept = $fresh + ( count( $this->kept ) + count( $fresh ) > self::MOST ? array() : $this->kept );
		}

		return array_map( static fn( string $name ): array|UnclearHost => $fresh[ $name ] ?? $known[ $name ], $names );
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
		$known     = $this->references->look( ...$ids );
		$others    = static fn( Scope $scope ): bool => $scope->id !== $upcoming?->id;
		$scopes    = array( ...array_values( array_filter( $known['in_force'], $others ) ), ...( null === $upcoming ? array() : array( $upcoming->scope() ) ) );
		$held      = array_values( array_filter( $known['on_hold'], $others ) );
		$resolver  = new Resolver( $scopes );
		$profiles  = self::need_only_ids( array( ...$scopes, ...$held ) ) ? array() : $this->hosts->profiles( $ids );
		$profiles  = array_map( static fn( array $host ): HostProfile => ( $profiles[ $host[0] ] ?? new HostProfile( $host[0] ) )->with_variation( $host[1] ), $hosts );
		$sets      = array_map( $resolver->resolve( ... ), $profiles );
		$known     = null === $upcoming ? array() : array( $upcoming->id => $upcoming );
		$documents = $known + $this->documents( array_diff_key( array_merge( ...array_column( $sets, 'revisions' ) ), $known ), null === $upcoming );

		$found = array();

		foreach ( $sets as $key => $set ) {
			$keys          = array() === $set->revisions && array() === $set->issues ? self::holding( $held, $profiles[ $key ] ) : array();
			$found[ $key ] = array() === $keys ? self::read( $hosts[ $key ][0], $set, $documents ) : UnclearHost::on_hold( $hosts[ $key ][0], $keys );
		}

		return $found;
	}

	/**
	 * @param array<string, int> $revisions By the ID of the definition.
	 * @param bool               $is_sale   Whether products without a definition have to be sold also when the table
	 *                                      cannot be read. Whoever writes has to know that.
	 * @return array<string, Definition|null> By the same ID. Null, or missing, refuses the products of a definition.
	 */
	private function documents( array $revisions, bool $is_sale ): array {
		try {
			return $this->revisions->documents( $revisions );
		} catch ( StorageFailure $error ) {
			if ( ! $is_sale || Transaction::is_open() ) {
				throw $error;
			}

			Repair::suspect();

			return array();
		}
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
	 * @param list<Scope> $held Of definitions that are paused or in the trash, see References::look().
	 * @return list<string> Keys of those without which the host would lack a part.
	 */
	public static function holding( array $held, HostProfile $host ): array {
		return array_values( array_unique( array_column( array_filter( $held, static fn( Scope $scope ): bool => null !== $scope->width( $host ) ), 'id' ) ) );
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
