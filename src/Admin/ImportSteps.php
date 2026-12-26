<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;

/**
 * How far a product is on the way from its old dropdowns to the new options, and the one thing to do now. It says in
 * words what the state in the database and the plan are; whether a step may be taken is checked where it is taken.
 */
final readonly class ImportSteps {
	/** Steps of every product, in this order. */
	public const COUNT = 5;

	/** Where a product stands. ImportText has a word for each. */
	public const FRESH       = 'new';
	public const DECIDING    = 'deciding';
	public const MISSING     = 'missing';
	public const READY       = 'ready';
	public const APPROVED    = 'approved';
	public const PREPARED    = 'prepared';
	public const CHANGED     = 'changed';
	public const LIVE        = 'live';
	public const PAUSED      = 'paused';
	public const TWICE       = 'twice';
	public const INTERRUPTED = 'interrupted';
	public const LEFT_OUT    = 'left_out';
	public const GONE        = 'gone';

	/** Places on the screen of a product. */
	public const OPTIONS = 'cwchoice-options';
	public const PRICES  = 'cwchoice-prices';
	public const GO      = 'cwchoice-go';

	/** What somebody can settle on that screen. Any other problem keeps the product from being imported. */
	public const UNDECIDED = array( 'undecided', 'paid_without_part' );
	private const PART     = array( 'part_missing', 'part_is_host', 'part_needs_variation', 'part_type' );
	private const PRICE    = array( 'price_unknown', 'price_differs', 'nothing_to_compare' );

	/**
	 * @param string       $status One of the words above.
	 * @param int          $done   Steps that are done.
	 * @param int          $open   Options about which nobody has decided.
	 * @param string       $next   What to do now. Empty when there is nothing.
	 * @param string       $anchor Where on the screen of the product.
	 * @param Problem|null $cause  What has to be repaired first.
	 */
	private function __construct(
		public string $status,
		public int $done,
		public int $open = 0,
		public string $next = '',
		public string $anchor = self::GO,
		public ?Problem $cause = null,
	) {}

	/**
	 * @param PlannedHost|null $host Null when the plan does not have the product, or nobody has made one.
	 * @param list<Problem>    $hold What keeps the product from going live, as far as it is known.
	 */
	public static function of( HostState $state, ?PlannedHost $host, array $hold = array() ): self {
		$path   = (string) $state->record->host_id;
		$status = $state->status();

		return match ( true ) {
			HostState::UNFINISHED === $status => new self( self::INTERRUPTED, 4, next: __( 'finish or undo what was interrupted', 'casoware-custom-choices' ) ),
			HostState::ACTIVE === $status     => new self( self::LIVE, self::COUNT ),
			HostState::CONFLICT === $status   => new self( self::TWICE, 4, cause: new Problem( IssueCode::OwnerConflict, $path, 'dropdowns_again' ) ),
			HostState::PAUSED === $status     => new self( self::PAUSED, 4, cause: new Problem( IssueCode::StaleRevision, $path, 'paused' ) ),
			null === $host                    => self::unplanned( $state ),
			PlannedHost::REPORT_ONLY === $host->state => new self( self::LEFT_OUT, 0, cause: new Problem( IssueCode::ProductUnavailable, $path, 'left_alone' ) ),
			PlannedHost::BLOCKED === $host->state     => self::blocked( $state, $host ),
			$state->has_edited_draft(), self::has_changed( $state, $host ) => new self( self::CHANGED, 2, next: __( 'look at what has changed, and approve it again', 'casoware-custom-choices' ) ),
			HostState::APPLIED === $status    => new self( self::PREPARED, 4, next: array() === $hold ? __( 'go live with this product', 'casoware-custom-choices' ) : '', cause: $hold[0] ?? null ),
			HostState::APPROVED === $status   => new self( self::APPROVED, 3, next: __( 'prepare the new options', 'casoware-custom-choices' ) ),
			default                           => new self( self::READY, 2, next: __( 'look at the prices, and approve', 'casoware-custom-choices' ), anchor: self::PRICES ),
		};
	}

	/** Whether the plan is another one than the one that was approved. */
	public static function has_changed( HostState $state, ?PlannedHost $host ): bool {
		return null !== $state->record->approval && $state->record->approval['digest'] !== $host?->digest;
	}

	/** Whether nothing on the import screen brings the product further: it is in the trash, or has something that cannot be imported. */
	public function is_left_out(): bool {
		return self::LEFT_OUT === $this->status;
	}

	/** Of a product on another page of the list, and of one that has no dropdowns any more. */
	private static function unplanned( HostState $state ): self {
		return match ( true ) {
			array() === $state->legacy                               => new self( self::GONE, 0 ),
			! PlannedHost::is_importable( (string) get_post_status( $state->record->host_id ) ) => new self( self::LEFT_OUT, 0 ),
			HostState::APPLIED === $state->status()                  => new self( self::PREPARED, 4 ),
			HostState::APPROVED === $state->status()                 => new self( self::APPROVED, 3 ),
			default                                                  => new self( array() === $state->record->mapping ? self::FRESH : self::DECIDING, 0 ),
		};
	}

	private static function blocked( HostState $state, PlannedHost $host ): self {
		$problems = $host->blocking();
		$known    = array( ...self::UNDECIDED, ...self::PART, ...self::PRICE );
		$unfit    = array_values( array_filter( $problems, static fn( Problem $problem ): bool => ! in_array( $problem->reason, $known, true ) ) );
		$open     = array_values( array_filter( $problems, static fn( Problem $problem ): bool => in_array( $problem->reason, self::UNDECIDED, true ) ) );
		$count    = array_sum( array_map( static fn( Problem $problem ): int => count( $problem->options ), $open ) );

		return match ( true ) {
			array() !== $unfit => new self( self::LEFT_OUT, 0, anchor: self::OPTIONS, cause: $unfit[0] ),
			array() !== $open  => new self(
				array() === $state->record->mapping ? self::FRESH : self::DECIDING,
				0,
				$count,
				/* translators: %d: number of options. */
				sprintf( _n( 'decide about %d option', 'decide about %d options', $count, 'casoware-custom-choices' ), $count ),
				self::field( $host, $open[0] )
			),
			in_array( $problems[0]->reason, self::PRICE, true ) => new self( self::MISSING, 1, anchor: self::PRICES, cause: $problems[0] ),
			default            => new self( self::MISSING, 0, anchor: self::field( $host, $problems[0] ), cause: $problems[0] ),
		};
	}

	/** The first field of the option that a problem is about. */
	private static function field( PlannedHost $host, Problem $problem ): string {
		foreach ( $host->source->groups as $group ) {
			if ( $group->key === $problem->path && array() !== $problem->options ) {
				$index = min( $problem->options );

				return "cwchoice-$group->field_id-$index-" . ( 'undecided' === $problem->reason ? 'use' : 'part' );
			}
		}

		return self::OPTIONS;
	}
}
