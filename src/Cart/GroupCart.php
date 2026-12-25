<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\ErrorText;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storage\Request;
use Casoware\CustomChoices\Storage\Requests;
use Casoware\CustomChoices\Storage\RequestState;
use Casoware\CustomChoices\Storage\StorageFailure;
use Closure;
use RuntimeException;
use stdClass;
use Throwable;
use WC_Cart;

/**
 * The only way to change a group in the cart. Every channel comes here with what the shopper asked for.
 *
 * Each operation validates the whole result first. Then, alone in the session, it makes sure that no other request
 * has changed the cart, changes it in memory, and stores it together with the note that the request is done. Whatever
 * goes wrong before that leaves the cart as it was.
 *
 * A request ID stands for one operation. The same request again gets the result of the first attempt; a client uses
 * a new ID when the shopper asks for something else.
 */
final readonly class GroupCart {
	public function __construct(
		private QuoteService $quotes,
		private Requests $requests,
		private StoredCart $stored,
		private GroupWriter $writer,
		private Assessor $assessor,
	) {}

	/**
	 * Put a new group into the cart.
	 *
	 * @param string          $request_id        8 to 64 letters, digits, hyphens and underscores.
	 * @param string|stdClass $selection         As JSON, or decoded with objects as stdClass.
	 * @param string          $quote_fingerprint Of the offer that the shopper saw.
	 */
	public function add( string $request_id, string|stdClass $selection, string $quote_fingerprint ): Outcome {
		return $this->operate(
			'add',
			$request_id,
			array( $selection, $quote_fingerprint ),
			null,
			function () use ( $selection, $quote_fingerprint ): Edit {
				$offer = self::accepted( $this->quotes->quote( $selection ), $quote_fingerprint );

				return new Edit( null, 1, $this->quotes->linked_part( $offer ), $offer );
			}
		);
	}

	/**
	 * Put another selection in the place of a group. It keeps its ID and its place.
	 *
	 * @param int             $version   Of the group that the shopper edited.
	 * @param string|stdClass $selection See add().
	 */
	public function replace( string $request_id, string $group_id, int $version, string|stdClass $selection, string $quote_fingerprint ): Outcome {
		return $this->operate(
			'replace',
			$request_id,
			array( $version, $selection, $quote_fingerprint ),
			$group_id,
			function ( WC_Cart $cart ) use ( $group_id, $version, $selection, $quote_fingerprint ): Edit {
				$group = self::find( $cart, $group_id, $version );

				$offer = self::accepted( $this->quotes->quote( $selection, $group_id ), $quote_fingerprint );

				return $this->rewrite( $group, $offer, whole: $offer );
			}
		);
	}

	/** The same build in another number. Choices that became ordinary rows keep theirs. */
	public function quantity( string $request_id, string $group_id, int $version, int $quantity ): Outcome {
		return $this->operate(
			'quantity',
			$request_id,
			array( $version, $quantity ),
			$group_id,
			function ( WC_Cart $cart ) use ( $group_id, $version, $quantity ): Edit {
				$group = $this->settled( $cart, $group_id, $version );

				if ( $quantity < 1 ) {
					throw Rejection::because( 'quantity_range', Group::HOST ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
				}

				$offer = self::valid( $this->quotes->again( $group->selection, $group_id, $quantity ) );

				if ( GroupState::Ok !== $group->state() && self::is_dearer_each( $group, $offer ) ) {
					throw Rejection::because( 'quote_changed', '', $offer ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
				}

				return $this->rewrite( $group, $offer );
			}
		);
	}

	/** Leave out one chosen product that the build does not need. An undo brings it back. */
	public function drop( string $request_id, string $group_id, int $version, string $path ): Outcome {
		return $this->operate(
			'drop',
			$request_id,
			array( $version, $path ),
			$group_id,
			function ( WC_Cart $cart ) use ( $group_id, $version, $path ): Edit {
				$group = $this->settled( $cart, $group_id, $version );
				$line  = $group->assessment?->offer?->plan?->line( $path );

				if ( null === $line || ! $line->removable ) {
					throw Rejection::because( 'linked_item', $path ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
				}

				return $this->rewrite( $group, self::valid( $this->quotes->again( $group->selection, $group_id, without: $path ) ), self::state( $group ) );
			}
		);
	}

	/** Take a group out of the cart, complete or not. */
	public function remove( string $request_id, string $group_id, int $version ): Outcome {
		return $this->operate(
			'remove',
			$request_id,
			array( $version ),
			$group_id,
			static function ( WC_Cart $cart ) use ( $group_id, $version ): Edit {
				$group = self::find( $cart, $group_id, $version );

				return new Edit( $group, $version, removed: self::state( $group ) );
			}
		);
	}

	/**
	 * Bring back what the last removal took away: the group, or the product that was dropped from it.
	 *
	 * When it costs more now, it comes back at the old price and the shopper has to accept the new one before the
	 * checkout, as if it had stayed in the cart.
	 */
	public function undo( string $request_id, string $group_id ): Outcome {
		return $this->operate(
			'undo',
			$request_id,
			array(),
			$group_id,
			function ( WC_Cart $cart ) use ( $group_id ): Edit {
				$removed = WC()->session->get( StoredCart::REMOVED );
				$group   = GroupGraph::read( $cart->cart_contents )[ $group_id ] ?? null;

				if ( ! is_array( $removed ) || $removed['group'] !== $group_id ) {
					throw Rejection::because( 'group_gone' );
				}

				if ( null !== $group && $group->version !== $removed['version'] + 1 ) {
					throw Rejection::because( 'cart_conflict' );
				}

				$offer  = self::valid( $this->quotes->again( $removed['selection'], $group_id ) );
				$change = $offer->change_since( $removed['record'] );

				if ( 'blocked' === $change || ( 'dearer' === $change && $removed['record']['basis'] !== $offer->plan?->record()['basis'] ) ) {
					throw Rejection::because( 'quote_changed', '', $offer ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
				}

				return new Edit( $group, ( $group->version ?? $removed['version'] ) + 1, $this->quotes->linked_part( $offer, $group_id ), null, $removed['independent'], 'dearer' === $change ? $removed['record'] : null, array(), $removed['apart'] ?? array() );
			}
		);
	}

	/**
	 * Agree to the price that a group costs now.
	 *
	 * @param string $quote_fingerprint Of the offer in its assessment.
	 */
	public function accept( string $request_id, string $group_id, int $version, string $quote_fingerprint ): Outcome {
		return $this->operate(
			'accept',
			$request_id,
			array( $version, $quote_fingerprint ),
			$group_id,
			function ( WC_Cart $cart ) use ( $group_id, $version, $quote_fingerprint ): Edit {
				self::find( $cart, $group_id, $version );
				$group = $this->assessor->group( $cart, $group_id );

				if ( null === $group || null === $group->assessment?->offer || GroupState::Blocked === $group->state() ) {
					throw $group->assessment->reason ?? Rejection::because( 'group_gone' );
				}

				return $this->rewrite( $group, self::accepted( $group->assessment->offer, $quote_fingerprint ) );
			}
		);
	}

	/**
	 * The groups of the cart, evaluated in this request.
	 *
	 * @return array<string, Group> By ID, in the order of the cart.
	 */
	public function groups(): array {
		return $this->assessor->groups( self::cart() );
	}

	/** WooCommerce removed the host by itself. Whoever repeats the request that added the group does not get it back. */
	public function forget( Group $group ): void {
		WC()->session->set( StoredCart::REMOVED, array() === self::state( $group ) ? null : self::state( $group ) );
		$this->assessor->note( $group->id, null );

		try {
			$this->requests->group_removed( Requests::session_hash( (string) WC()->session->get_customer_id() ), $group->id );
		} catch ( StorageFailure $error ) {
			// The group is gone from the cart all the same, and a replay looks there.
			self::log( $error );
		}
	}

	/**
	 * @param array<mixed>           $input    Everything else that the client sent.
	 * @param string|null            $group_id Null for a new group.
	 * @param Closure(WC_Cart): Edit $prepare  Validates; throws a Rejection.
	 */
	private function operate( string $operation, string $request_id, array $input, ?string $group_id, Closure $prepare ): Outcome {
		$edit    = null;
		$refusal = new RuntimeException( 'Nothing was prepared.' );

		try {
			$cart = self::cart();

			try {
				$edit = $prepare( $cart );
			} catch ( Throwable $error ) {
				// Not the last word: a replay gets its old result, and against a stale cart nothing was validated.
				$refusal = $error;
			}

			return $this->stored->alone(
				function ( string $session_hash, Closure $confirm ) use ( $operation, $request_id, $input, $group_id, $cart, $edit, $refusal ): Outcome {
					$request    = $this->requests->begin( $session_hash, $request_id, hash( 'sha256', (string) wp_json_encode( array( $operation, $group_id, $input ) ) ), $group_id ?? wp_generate_uuid4() );
					$is_current = $this->stored->is_current();

					if ( ! $is_current ) {
						$this->stored->reload();
					}

					$earlier = $this->replay( $cart, $operation, $request );

					if ( null !== $earlier ) {
						return $earlier;
					}

					try {
						if ( ! $is_current ) {
							throw Rejection::because( 'cart_conflict' );
						}

						$this->writer->carry_out(
							$cart,
							$edit ?? throw $refusal,
							$request->group_id,
							$request->request_id,
							function () use ( $confirm, $operation, $request ): void {
								$confirm();
								$this->stored->write( fn() => $this->finish( $operation, $request ) );
							}
						);
					} catch ( Throwable $error ) {
						$this->requests->failed( $request );

						// Something without a lease, such as a checkout, has changed the cart just now.
						if ( $is_current && 'cart_conflict' === Rejection::from( $error )->code() && ! $this->stored->is_current() ) {
							$this->stored->reload();
						}

						throw $error;
					}

					$this->assessor->note( $request->group_id, null === $edit->accepted ? $edit->offer : null );

					return new Outcome( $this->assessor->group( $cart, $request->group_id ) );
				}
			);
		} catch ( Throwable $error ) {
			$rejection = Rejection::from( $error );

			if ( 'commit_failed' !== $rejection->code() ) {
				wc_get_logger()->info( "The cart operation $operation was refused: {$rejection->code()}.", array( 'source' => 'casoware-custom-choices' ) );
			} elseif ( null !== $rejection->getPrevious() ) {
				self::log( $error );
			}

			return new Outcome( null, $rejection );
		}
	}

	/**
	 * The result of an earlier attempt, or null when there is none and the operation has to be carried out.
	 */
	private function replay( WC_Cart $cart, string $operation, Request $request ): ?Outcome {
		$group = GroupGraph::read( $cart->cart_contents )[ $request->group_id ] ?? null;

		if ( RequestState::Pending === $request->state ) {
			// Without transactions, an attempt that died can have stored the cart just before.
			$is_stored = match ( $operation ) {
				'remove' => $request->is_interrupted && null === $group,
				// No other request puts a group with this ID into the cart. It can have been edited since.
				'add'    => null !== $group,
				default  => $request->request_id === $group?->request,
			};

			if ( ! $is_stored ) {
				return null;
			}

			try {
				$this->finish( $operation, $request );
			} catch ( StorageFailure $error ) {
				// The group is in the cart, and the next replay finds it there.
				self::log( $error );
			}
		} elseif ( null === $group && ( 'remove' !== $operation || RequestState::Removed === $request->state ) ) {
			throw Rejection::because( 'group_gone' );
		}

		return new Outcome( null === $group ? null : $this->assessor->group( $cart, $group->id ), null, true );
	}

	private function finish( string $operation, Request $request ): void {
		if ( 'remove' === $operation ) {
			$this->requests->group_removed( $request->session_hash, $request->group_id );
		}

		$this->requests->done( $request );
	}

	/**
	 * @param Offer                     $offer   What the group will be.
	 * @param array<string, mixed>|null $removed See Edit.
	 * @param Offer|null                $whole   See Edit.
	 */
	private function rewrite( Group $group, Offer $offer, ?array $removed = null, ?Offer $whole = null ): Edit {
		return new Edit( $group, $group->version + 1, $this->quotes->linked_part( $offer, $group->id ), $whole, $group->independent, null, $removed, $group->apart );
	}

	/**
	 * A group that the shopper can change without configuring it again. A price that waits for approval comes first,
	 * so that no other change approves it in passing.
	 */
	private function settled( WC_Cart $cart, string $group_id, int $version ): Group {
		self::find( $cart, $group_id, $version );
		$group = $this->assessor->group( $cart, $group_id ) ?? throw Rejection::because( 'group_gone' );

		// With other units an evaluation that failed can succeed, for example when stock ran low.
		if ( null === $group->host_key || ( GroupState::Ok !== $group->state() && true === $group->assessment?->offer?->is_valid() ) ) {
			throw $group->assessment->reason ?? Rejection::because( 'linked_item' );
		}

		return $group;
	}

	/**
	 * Whether a unit of any row costs more than the shopper accepted. Without a valid evaluation at the old quantity,
	 * nothing else says so.
	 */
	private static function is_dearer_each( Group $group, Offer $offer ): bool {
		foreach ( $offer->plan->lines ?? array() as $line ) {
			// The shop decides what an ordinary row costs.
			if ( $line->independent ) {
				continue;
			}

			$before = $group->units[ $line->path ] ?? 0;

			if ( $line->amount * $before > ( $group->record['amounts'][ $line->path ] ?? 0 ) * $line->units || 0 === $before ) {
				return true;
			}
		}

		return false;
	}

	private static function find( WC_Cart $cart, string $group_id, int $version ): Group {
		$group = GroupGraph::read( $cart->cart_contents )[ $group_id ] ?? throw Rejection::because( 'group_gone' );

		return $group->version === $version ? $group : throw Rejection::because( 'cart_conflict' );
	}

	private static function valid( Offer $offer ): Offer {
		return array() === $offer->issues ? $offer : throw Rejection::with( $offer->issues, $offer ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
	}

	private static function accepted( Offer $offer, string $quote_fingerprint ): Offer {
		return self::valid( $offer )->matches( $quote_fingerprint ) ? $offer : throw Rejection::because( 'quote_changed', '', $offer ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
	}

	/**
	 * What an undo needs. Nothing without a host, because nobody knows then what the group was.
	 *
	 * @return array<string, mixed>
	 */
	private static function state( Group $group ): array {
		return null === $group->host_key ? array() : array(
			'group'       => $group->id,
			'version'     => $group->version,
			'selection'   => $group->selection,
			'record'      => $group->record,
			'independent' => $group->independent,
			'apart'       => $group->apart,
		);
	}

	private static function cart(): WC_Cart {
		$cart = StoredCart::cart();
		$cart->get_cart();

		return $cart;
	}

	private static function log( Throwable $error ): void {
		wc_get_logger()->error( 'A cart operation failed: ' . ErrorText::of( $error ), array( 'source' => 'casoware-custom-choices' ) );
	}
}
