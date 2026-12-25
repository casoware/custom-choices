<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Storage\CheckRecords;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Closure;

/**
 * Checks every host of a definition and then puts it in force, in as many requests as that takes.
 *
 * Each request works for a while, part by part, and stores what it has found. The caller is told how far the check is and
 * asks again with the same request. It hands over no state, so there is nothing that it could make up. When it never
 * comes back, nothing has happened, and the record expires.
 *
 * What an earlier request has checked can have changed since. So before the end every part is compared with the store
 * (HostFacts), and only those that differ are checked again. The definition itself and its products are always checked
 * in the last request. A comparison that does not fit into one request goes on in the next one, without starting over.
 * That way it comes to an end however often products change.
 *
 * Two requests that work on the same check at once disturb nothing. Each stores only what it has seen itself, and the
 * lock version decides which of them puts the definition in force.
 */
final class PublicationRun {
	/** Problems after which nobody looks further. */
	public const MAX_PROBLEMS = 100;

	/** Products of a part. */
	private const PAGE = 100;

	/** Products and variations that are compared at a time. That costs less than checking them. */
	private const COMPARED = array( 500, 2500 );

	/** Seconds after which a request that is still at work stores what it has. It could be ended from outside. */
	private const SAVE_AFTER = 2;

	/** Seconds after which nobody relies on what was wrong before, or on a comparison that was not finished. */
	private const PATIENCE = 60;

	private readonly float $start;

	private float $saved;

	private CheckedParts $parts;

	private TargetsChange $change;

	/** Of the definition and its products. Null when this request has not looked at them. */
	private ?Findings $general = null;

	/** What an earlier request has found there. */
	private Findings $earlier;

	/**
	 * @param string $key    Stands for everything that the check depends on, except for the store.
	 * @param bool   $is_new Whether the definition was never in force.
	 */
	public function __construct(
		private readonly Database $database,
		private readonly CheckRecords $records,
		private readonly PublicationCheck $products,
		private readonly HostConflicts $conflicts,
		private readonly Definition $definition,
		private readonly string $key,
		private readonly bool $is_new,
	) {
		$this->start   = self::now();
		$this->saved   = $this->start;
		$this->change  = new TargetsChange( $database, $definition->id, $definition );
		$this->parts   = new CheckedParts();
		$this->earlier = new Findings( array() );
	}

	/**
	 * @param float                       $seconds     After so many, the request ends with the part that it is at.
	 * @param Closure(): bool             $is_outdated Whether the definition has changed since its author has seen it.
	 * @param Closure(): StoredDefinition $carry_out   Puts it in force, or refuses.
	 * @return StoredDefinition|CheckProgress The definition in force, or how far the check is.
	 * @throws InvalidInput  When the document or other definitions are in the way.
	 * @throws UnfitProducts When products are.
	 */
	public function work( float $seconds, Closure $is_outdated, Closure $carry_out ): StoredDefinition|CheckProgress {
		if ( ! $this->load() ) {
			$this->general = $this->look_at_definition();
		}

		// Every request does one thing at least. Otherwise a very slow machine would never come to an end.
		$is_first = true;

		while ( true ) {
			$gap      = $this->parts->gap();
			$doubtful = $this->parts->doubtful();

			if ( count( $this->findings()->problems ) >= self::MAX_PROBLEMS ) {
				$this->refuse();
			}

			if ( null !== $gap ) {
				$this->parts->add( $this->check( ...$gap ) );

				if ( null !== $this->parts->gap() ) {
					self::forget_products();
				}
			} elseif ( array() !== $doubtful ) {
				// It is worth more the shorter it takes, so it begins with enough time to get to its end.
				if ( ! $is_first && ! $this->parts->is_comparing && $this->elapsed() > $seconds / 2 ) {
					return $this->pause();
				}

				$this->parts->is_comparing = true;
				$this->compare( $doubtful );
			} else {
				$this->general ??= $this->look_at_definition();
				$found           = $this->findings();

				if ( array() !== $found->issues || array() !== $found->problems ) {
					$this->refuse();
				}

				$published = $this->publish( $is_outdated, $carry_out );

				if ( null !== $published ) {
					$this->records->delete( $this->key );

					return $published;
				}
			}

			if ( $this->elapsed() >= $seconds ) {
				return $this->pause();
			}

			if ( self::now() - $this->saved > self::SAVE_AFTER ) {
				$this->save();
			}

			$is_first = false;
		}
	}

	/**
	 * A part from the beginning of a gap. It ends with the gap, or earlier.
	 */
	private function check( int $after, ?int $until ): CheckedPart {
		$page  = $this->change->page( $after, self::PAGE, $until );
		$until = $page->next ?? $until;

		// The facts come first, so that a change during the check is noticed as well.
		return new CheckedPart( $after, $until, HostFacts::between( $this->products->facts( $page ), $after, $until ), $this->conflicts->on( $page, $this->definition ), $this->products->on( $page, $this->definition ), true );
	}

	/**
	 * Compare the first of these parts with the store. Those that differ leave a gap.
	 *
	 * @param non-empty-list<CheckedPart> $parts In their order.
	 */
	private function compare( array $parts ): void {
		$page  = $this->change->page( $parts[0]->after, self::COMPARED[0], end( $parts )->until, self::COMPARED[1] );
		$facts = $this->products->facts( $page );

		foreach ( $parts as $index => $part ) {
			$is_covered = null === $page->next || ( null !== $part->until && $part->until <= $page->next );

			if ( $is_covered && HostFacts::between( $facts, $part->after, $part->until ) === $part->facts ) {
				$this->parts->confirm( $part );
			} elseif ( $is_covered || 0 === $index ) {
				// The first one always fits onto the page, unless it has got many more products.
				$this->parts->drop( $part );
			}
		}
	}

	private function look_at_definition(): Findings {
		return new Findings( PublicationCheck::document( $this->definition, $this->is_new ), $this->products->of( $this->definition ) );
	}

	/** Everything that was found so far. */
	private function findings(): Findings {
		$general = $this->general ?? $this->earlier;

		return new Findings( HostConflicts::once( array( ...$general->issues, ...$this->parts->issues() ) ), array( ...$general->problems, ...$this->parts->problems() ) );
	}

	/**
	 * @throws InvalidInput
	 * @throws UnfitProducts
	 */
	private function refuse(): void {
		$found = $this->findings();
		$this->records->delete( $this->key );

		if ( array() !== $found->problems ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
			throw new UnfitProducts( array_slice( $found->problems, 0, self::MAX_PROBLEMS ), $found->issues );
		}

		InvalidInput::throw_if( $found->issues );
	}

	/**
	 * Everyone who publishes waits here for the one before. Whoever finds that other definitions are in force than those
	 * that the hosts were compared with, compares them again.
	 *
	 * @param Closure(): bool             $is_outdated
	 * @param Closure(): StoredDefinition $carry_out
	 * @return StoredDefinition|null Null when it has to be compared again.
	 */
	private function publish( Closure $is_outdated, Closure $carry_out ): ?StoredDefinition {
		$result = $this->database->atomically(
			function () use ( $is_outdated, $carry_out ): StoredDefinition|TargetsChange {
				// In the order of the primary key and with no other index, so that nobody waits for each other.
				$this->database->run( 'SELECT id FROM %i FORCE INDEX (PRIMARY) ORDER BY id FOR UPDATE', Database::table( 'definitions' ) );
				$change = new TargetsChange( $this->database, $this->definition->id, $this->definition );

				return $change->basis === $this->change->basis || $is_outdated() ? $carry_out() : $change;
			}
		);

		if ( $result instanceof StoredDefinition ) {
			return $result;
		}

		$this->change = $result;
		$this->parts->doubt();
		$this->parts->is_comparing = true;

		return null;
	}

	private function pause(): CheckProgress {
		$this->save();
		$found = $this->findings();

		list( $checked, $total ) = $this->change->progress( $this->parts->reached() );

		return new CheckProgress( $checked, $total, $found->issues, $found->problems );
	}

	private function save(): void {
		$general     = $this->general ?? $this->earlier;
		$this->saved = self::now();

		$this->records->save(
			$this->key,
			$this->parts->to_array() + array(
				'basis'   => $this->change->basis,
				'general' => ( new CheckedPart( 0, null, '', $general->issues, $general->problems, true ) )->to_array(),
			)
		);
	}

	/** Go on with what an earlier request has stored. False when the definition itself has to be looked at now. */
	private function load(): bool {
		$record = $this->records->load( $this->key );

		if ( null === $record ) {
			// Nobody may ever go on with the check that begins now, or with an older one.
			$this->records->delete_expired();

			return false;
		}

		$general       = CheckedPart::from_array( $record['data']['general'] );
		$this->parts   = CheckedParts::from_array( $record['data'] );
		$this->earlier = new Findings( $general->issues, $general->problems );
		$is_abandoned  = $record['age'] > self::PATIENCE;

		if ( $is_abandoned ) {
			$this->parts->forget_problems();
		}

		if ( $is_abandoned || ! $this->parts->is_comparing || $record['data']['basis'] !== $this->change->basis ) {
			$this->parts->doubt();
		}

		return ! $is_abandoned;
	}

	/** Those of one part are not needed for the next one. */
	public static function forget_products(): void {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	private function elapsed(): float {
		return self::now() - $this->start;
	}

	private static function now(): float {
		return hrtime( true ) / 1e9;
	}
}
