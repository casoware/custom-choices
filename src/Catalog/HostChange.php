<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\ResolvedSet;

/** What applies to one host before and after a change. */
final readonly class HostChange {
	/**
	 * @param int|null  $variation_id  Null for the product, before a variation is chosen.
	 * @param list<int> $variation_ids Enabled variations of the product for which the same holds.
	 * @param bool      $was_on_hold   Whether nobody can buy the host now, see UnclearHost::on_hold().
	 * @param bool      $is_on_hold    The same after the change.
	 */
	public function __construct(
		public int $product_id,
		public ?int $variation_id,
		public ResolvedSet $before,
		public ResolvedSet $after,
		public array $variation_ids = array(),
		public bool $was_on_hold = false,
		public bool $is_on_hold = false,
	) {}

	/** Whether the definition is in force for the host before or after, or the change makes a difference for others. */
	public function concerns( string $id ): bool {
		return isset( $this->before->revisions[ $id ] ) || isset( $this->after->revisions[ $id ] ) || $this->was_on_hold || $this->is_on_hold || $this->before != $this->after; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Compares the contents of two objects.
	}

	/** Whether the same happens to another host. */
	public function is_like( self $other ): bool {
		return array( $this->before, $this->after, $this->was_on_hold, $this->is_on_hold ) == array( $other->before, $other->after, $other->was_on_hold, $other->is_on_hold ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Compares the contents of two objects.
	}

	/**
	 * Why the change must not happen: afterwards nobody can say what applies to the host, and the definition has a part in it.
	 *
	 * @return list<Issue>
	 */
	public function conflicts( string $id ): array {
		$is_involved = array() === $this->before->issues || array() !== array_filter( $this->after->issues, static fn( Issue $issue ): bool => str_starts_with( $issue->path, "$id/" ) );

		return $is_involved ? $this->after->issues : array();
	}
}
