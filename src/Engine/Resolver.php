<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\Definition\Scope;

/**
 * Finds the definitions that apply to a host, in their order.
 *
 * Exclusions come first: an excluded definition neither applies nor replaces another one. Then each definition that
 * others replace gives way to the one with the narrowest target, and among equally narrow ones to the one with the
 * lowest priority. When that leaves two, nobody can say which one the merchant meant, and the host is refused.
 * What stays applies in ascending priority, then by ID.
 */
final readonly class Resolver {
	/** @var array<int, list<Scope>> Of definitions that can only apply to this product. */
	private array $by_product;

	/** @var list<Scope> */
	private array $others;

	/**
	 * @param list<Scope> $scopes Of the published definitions. When a definition has several, one that applies is enough.
	 */
	public function __construct( array $scopes ) {
		$by_product = array();
		$others     = array();

		foreach ( $scopes as $scope ) {
			$product = $scope->only_product();

			if ( null === $product ) {
				$others[] = $scope;
			} else {
				$by_product[ $product ][] = $scope;
			}
		}

		$this->by_product = $by_product;
		$this->others     = $others;
	}

	public function resolve( HostProfile $host ): ResolvedSet {
		$scopes = array();
		$widths = array();

		foreach ( array( ...$this->others, ...$this->by_product[ $host->product_id ] ?? array() ) as $scope ) {
			$width = $scope->width( $host );

			if ( null !== $width && $width < ( $widths[ $scope->id ] ?? PHP_INT_MAX ) ) {
				$scopes[ $scope->id ] = $scope;
				$widths[ $scope->id ] = $width;
			}
		}

		uasort( $scopes, static fn( Scope $a, Scope $b ): int => array( $a->priority, $a->id ) <=> array( $b->priority, $b->id ) );
		$issues = self::cycles( $scopes );

		if ( array() !== $issues ) {
			return new ResolvedSet( array(), $issues );
		}

		$rivals = array();

		foreach ( $scopes as $scope ) {
			if ( isset( $scopes[ (string) $scope->replaces ] ) ) {
				$rivals[ (string) $scope->replaces ][] = $scope;
			}
		}

		$found = array();

		foreach ( $scopes as $scope ) {
			// One that takes the place of another is reached from there.
			if ( isset( $scopes[ (string) $scope->replaces ] ) ) {
				continue;
			}

			while ( isset( $rivals[ $scope->id ] ) ) {
				$best = self::best( $rivals[ $scope->id ], $widths );

				if ( count( $best ) > 1 ) {
					array_push( $issues, ...array_map( static fn( Scope $rival ): Issue => new Issue( IssueCode::AmbiguousReplacement, "{$rival->id}/replaces" ), $best ) );
				}

				$scope = $best[0];
			}

			$found[ $scope->id ] = true;
		}

		// Each has the place of its own priority, not the one of the definition that it replaces.
		return new ResolvedSet( array_map( static fn( Scope $scope ): int => $scope->revision, array_intersect_key( $scopes, $found ) ), $issues );
	}

	/**
	 * @param non-empty-list<Scope> $rivals By priority.
	 * @param array<string, int>    $widths By definition.
	 * @return non-empty-list<Scope> More than one when nothing tells them apart.
	 */
	private static function best( array $rivals, array $widths ): array {
		$rank = static fn( Scope $scope ): array => array( $widths[ $scope->id ], $scope->priority );
		$best = min( array_map( $rank, $rivals ) );

		return array_values( array_filter( $rivals, static fn( Scope $scope ): bool => $rank( $scope ) === $best ) );
	}

	/**
	 * Definitions that replace each other in a circle would all give way, and the host would be sold without any.
	 *
	 * @param array<string, Scope> $scopes That apply.
	 * @return list<Issue>
	 */
	private static function cycles( array $scopes ): array {
		$issues = array();

		foreach ( $scopes as $id => $scope ) {
			$next = $scope->replaces;

			for ( $steps = count( $scopes ); $steps > 0 && $next !== $id && isset( $scopes[ (string) $next ] ); $steps-- ) {
				$next = $scopes[ $next ]->replaces;
			}

			if ( $next === $id ) {
				$issues[] = new Issue( IssueCode::Cycle, "$id/replaces" );
			}
		}

		return $issues;
	}
}
