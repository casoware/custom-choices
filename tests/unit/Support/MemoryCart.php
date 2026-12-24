<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Support;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Change;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;
use DateTimeImmutable;

/**
 * A cart made of plans only: enough to run the actions of the vectors without a shop.
 *
 * A group is stored as a session would store it: the normalized selection and the record of its plan, as text.
 */
final class MemoryCart {
	/** @var array<string, array{selection: string, record: string}> By name. */
	private array $groups = array();

	/** @var array{name: string, group: array{selection: string, record: string}}|null */
	private ?array $removed = null;

	/** @var array<string, Definition> The published revision by definition ID. */
	private array $published = array();

	/**
	 * @param array<string, Definition>        $definitions
	 * @param array<int, array<string, mixed>> $catalog Rows of the vectors.
	 * @param array<int, int>                  $retail  Units of unrelated rows by product.
	 * @param array<int, int>                  $demand  Further demand by stock owner.
	 */
	public function __construct( array $definitions, private array $catalog, private readonly array $retail = array(), private readonly array $demand = array() ) {
		foreach ( $definitions as $definition ) {
			$this->publish( $definition );
		}
	}

	public function publish( Definition $definition ): void {
		$this->published[ $definition->id ] = $definition;
	}

	/**
	 * @param array<int, array<string, mixed>> $changes
	 */
	public function change_catalog( array $changes ): void {
		foreach ( $changes as $id => $change ) {
			$this->catalog[ $id ] = array_replace( $this->catalog[ $id ], $change );
		}
	}

	/**
	 * Evaluates a selection against the rest of the cart.
	 *
	 * @param string|null $group The group that the selection replaces; its own demand does not count.
	 */
	public function quote( Selection $selection, ?string $group = null ): Plan {
		$demand = $this->demand;
		$units  = $this->retail;

		foreach ( $this->retail as $id => $count ) {
			$owner = VectorCatalog::owner( $this->catalog[ $id ], $id );

			if ( null !== $owner ) {
				$demand[ $owner ] = ( $demand[ $owner ] ?? 0 ) + $count;
			}
		}

		foreach ( $this->plans_without( $group ) as $plan ) {
			foreach ( $plan->demand as $taken ) {
				$demand[ $taken->owner_id ] = ( $demand[ $taken->owner_id ] ?? 0 ) + $taken->units;
			}

			foreach ( $plan->lines as $line ) {
				$units[ $line->product->concrete_id() ] = ( $units[ $line->product->concrete_id() ] ?? 0 ) + $line->units;
			}
		}

		return $this->evaluate( $selection, $demand, $units );
	}

	/**
	 * Adds a group. The same name again is the replay of a finished request and changes nothing.
	 *
	 * @param string|null $fingerprint Of the quote that the shopper accepted.
	 * @return list<Issue>
	 */
	public function commit( string $name, Selection $selection, ?string $fingerprint = null ): array {
		return isset( $this->groups[ $name ] ) ? array() : $this->write( $name, $this->quote( $selection ), $fingerprint );
	}

	/**
	 * Replaces a group as a unit, or leaves it as it was.
	 *
	 * @return list<Issue>
	 */
	public function replace( string $name, Selection $selection ): array {
		return $this->write( $name, $this->quote( $selection, $name ), null );
	}

	public function remove( string $name ): void {
		$this->removed = array(
			'name'  => $name,
			'group' => $this->groups[ $name ],
		);
		unset( $this->groups[ $name ] );
	}

	/**
	 * Puts the last removed group back after a new evaluation.
	 *
	 * @return list<Issue>
	 */
	public function undo(): array {
		if ( null === $this->removed ) {
			return array( new Issue( IssueCode::GroupGone ) );
		}

		return $this->write( $this->removed['name'], $this->quote( $this->current( $this->removed['group']['selection'] ) ), null );
	}

	/**
	 * Evaluates every group again, as each cart request and the checkout do. A group with the same or lower amounts
	 * is adopted, any other stays as it was and blocks.
	 *
	 * @return array{changes: array<string, Change>, issues: list<Issue>}
	 */
	public function load(): array {
		$changes = array();
		$issues  = array();

		foreach ( $this->groups as $name => $group ) {
			$plan             = $this->quote( $this->current( $group['selection'] ), $name );
			$changes[ $name ] = $plan->change_since( json_decode( $group['record'], true, 8, JSON_THROW_ON_ERROR ) );
			array_push( $issues, ...$plan->issues );

			if ( in_array( $changes[ $name ], array( Change::None, Change::Cheaper ), true ) ) {
				$this->write( $name, $plan, null );
			}
		}

		return array(
			'changes' => $changes,
			'issues'  => $issues,
		);
	}

	/**
	 * What the customer typed and chose, under the revisions that the group was accepted with.
	 */
	public function selection( string $name ): Selection {
		return Selection::from_json( $this->groups[ $name ]['selection'] );
	}

	/**
	 * Plan of every group in the present state of the shop.
	 *
	 * @return array<string, Plan>
	 */
	public function plans(): array {
		$plans = array();

		foreach ( $this->groups as $name => $group ) {
			$plans[ $name ] = $this->quote( $this->current( $group['selection'] ), $name );
		}

		return $plans;
	}

	/**
	 * Rows that the cart shows, blocked groups included.
	 *
	 * @return array<string, array<string, int>> Amounts by path by group.
	 */
	public function rows(): array {
		return array_map( static fn( array $group ): array => json_decode( $group['record'], true, 8, JSON_THROW_ON_ERROR )['amounts'], $this->groups );
	}

	/**
	 * Minor units of the unrelated rows, at catalog prices.
	 */
	public function retail_amount(): int {
		return array_sum( array_map( fn( int $id, int $units ): int => $this->catalog[ $id ]['active'] * $units, array_keys( $this->retail ), $this->retail ) );
	}

	/**
	 * Units by stock owner of the unrelated rows and of all groups.
	 *
	 * @return array<int, int>
	 */
	public function total_demand(): array {
		$total = array();

		foreach ( $this->plans() as $plan ) {
			foreach ( $plan->demand as $demand ) {
				$total[ $demand->owner_id ] = $demand->units + $demand->elsewhere;
			}
		}

		return $total;
	}

	/**
	 * @return list<Issue>
	 */
	private function write( string $name, Plan $plan, ?string $fingerprint ): array {
		if ( ! $plan->is_valid() ) {
			return $plan->issues;
		}

		if ( null !== $fingerprint && $fingerprint !== $plan->quote_fingerprint ) {
			return array( new Issue( IssueCode::QuoteChanged ) );
		}

		$this->groups[ $name ] = array(
			'selection' => $plan->selection->canonical_json(),
			'record'    => json_encode( $plan->record(), JSON_THROW_ON_ERROR ),
		);

		return array();
	}

	/**
	 * A stored selection under the revisions that are published now.
	 */
	private function current( string $json ): Selection {
		$selection = Selection::from_json( $json );
		$keys      = array_map( static fn( Definition $definition ): string => $definition->key(), $this->definitions_of( $selection ) );

		return $selection->with_revisions( implode( '+', $keys ) );
	}

	/**
	 * @return list<Definition>
	 */
	private function definitions_of( Selection $selection ): array {
		return array_map( fn( string $key ): Definition => $this->published[ explode( '@', $key )[0] ], $selection->revision_keys() );
	}

	/**
	 * Demand of the other groups comes from what they need by themselves.
	 *
	 * @return list<Plan>
	 */
	private function plans_without( ?string $name ): array {
		$others = null === $name ? $this->groups : array_diff_key( $this->groups, array( $name => true ) );

		return array_values( array_map( fn( array $group ): Plan => $this->evaluate( $this->current( $group['selection'] ), array(), array() ), $others ) );
	}

	/**
	 * @param array<int, int> $demand
	 * @param array<int, int> $units
	 */
	private function evaluate( Selection $selection, array $demand, array $units ): Plan {
		return ( new Evaluator() )->evaluate(
			$this->definitions_of( $selection ),
			$selection,
			VectorCatalog::snapshot( $this->catalog, $demand, $units ),
			new PriceContext( 'USD', 2 ),
			new DateTimeImmutable( '2026-12-24 12:00:00' )
		);
	}
}
