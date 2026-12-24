<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Which cart operations a session has asked for, so that a repeated request is not carried out twice.
 *
 * Call begin(), done() and failed() while holding the lease of the session: the lease keeps two attempts of one
 * request apart. The rows use the connection of the site, so they share the fate of the session that is written
 * in the same transaction. They hold hashes and IDs, never an answer.
 */
final readonly class Requests {
	private const DAYS = 7;

	public function __construct( private Database $database ) {}

	/** What stands for a WooCommerce session (its customer ID) in the tables and in the name of its lease. */
	public static function session_hash( string $customer_id ): string {
		return hash_hmac( 'sha256', $customer_id, wp_salt( 'nonce' ) );
	}

	/**
	 * Register an operation, or find it when it is a replay.
	 *
	 * @param string $request_id Chosen by the client.
	 * @param string $input_hash SHA-256 of everything else that the client sent.
	 * @param string $group_id   UUID of the group to change, or a new one for a group to add.
	 * @throws InvalidInput When the request ID is malformed.
	 * @throws Refused      With request_conflict when the ID was used for another input.
	 */
	public function begin( string $session_hash, string $request_id, string $input_hash, string $group_id ): Request {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{8,64}$/D', $request_id ) ) {
			InvalidInput::throw_if( array( new Issue( IssueCode::MalformedInput, 'requestId' ) ) );
		}

		$table = Database::table( 'requests' );
		$now   = Clock::now();

		$this->database->run( 'DELETE FROM %i WHERE session_hash = %s AND request_id = %s AND expires_at < %s', $table, $session_hash, $request_id, Database::date( $now ) );

		$is_new = 1 === $this->database->run(
			'INSERT IGNORE INTO %i (session_hash, request_id, input_hash, state, group_id, expires_at) VALUES (%s, %s, %s, %s, %s, %s)',
			$table,
			$session_hash,
			$request_id,
			$input_hash,
			RequestState::Pending->value,
			$group_id,
			Database::date( $now->modify( '+' . self::DAYS . ' days' ) )
		);

		// A locking read sees the row of another process also from an older snapshot.
		$row = $this->database->rows( 'SELECT input_hash, state, group_id FROM %i WHERE session_hash = %s AND request_id = %s FOR UPDATE', $table, $session_hash, $request_id )[0] ?? null;

		if ( null === $row ) {
			throw new StorageFailure( 'A request was not stored.' );
		}

		if ( $row['input_hash'] !== $input_hash ) {
			Refused::because( IssueCode::RequestConflict );
		}

		$state   = RequestState::from( (string) $row['state'] );
		$request = new Request( $session_hash, $request_id, (string) $row['group_id'], RequestState::Failed === $state ? RequestState::Pending : $state, ! $is_new && RequestState::Pending === $state );

		if ( RequestState::Failed === $state ) {
			$this->record( $request, RequestState::Pending );
		}

		return $request;
	}

	/** The cart with the result is stored. */
	public function done( Request $request ): void {
		$this->record( $request, RequestState::Done );
	}

	/** Nothing of the operation is left in the cart. */
	public function failed( Request $request ): void {
		$this->record( $request, RequestState::Failed );
	}

	/** The group left the cart of the session. A replay of what created or changed it must not bring it back. */
	public function group_removed( string $session_hash, string $group_id ): void {
		$this->database->run(
			'UPDATE %i SET state = %s WHERE session_hash = %s AND group_id = %s AND state = %s',
			Database::table( 'requests' ),
			RequestState::Removed->value,
			$session_hash,
			$group_id,
			RequestState::Done->value
		);
	}

	public function delete_expired(): int {
		return $this->database->run( 'DELETE FROM %i WHERE expires_at < %s', Database::table( 'requests' ), Database::date( Clock::now() ) );
	}

	private function record( Request $request, RequestState $state ): void {
		$this->database->run( 'UPDATE %i SET state = %s WHERE session_hash = %s AND request_id = %s', Database::table( 'requests' ), $state->value, $request->session_hash, $request->request_id );
	}
}
