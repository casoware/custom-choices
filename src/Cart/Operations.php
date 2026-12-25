<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Storage\RateLimits;

/**
 * What shoppers may ask of the groups in their cart. The form without JavaScript and the Store API both send their
 * input here, so it is checked, counted and carried out in the same way.
 */
final readonly class Operations {
	private const PER_MINUTE = 30;

	/** Required fields by operation, with their types. */
	private const FIELDS = array(
		'add'      => array(
			'requestId'        => 'string',
			'selection'        => 'string',
			'quoteFingerprint' => 'string',
		),
		'replace'  => array(
			'requestId'        => 'string',
			'groupId'          => 'string',
			'groupVersion'     => 'integer',
			'selection'        => 'string',
			'quoteFingerprint' => 'string',
		),
		'quantity' => array(
			'requestId'    => 'string',
			'groupId'      => 'string',
			'groupVersion' => 'integer',
			'quantity'     => 'integer',
		),
		'remove'   => array(
			'requestId'    => 'string',
			'groupId'      => 'string',
			'groupVersion' => 'integer',
		),
		'undo'     => array(
			'requestId' => 'string',
			'groupId'   => 'string',
		),
		'accept'   => array(
			'requestId'        => 'string',
			'groupId'          => 'string',
			'groupVersion'     => 'integer',
			'quoteFingerprint' => 'string',
		),
	);

	public function __construct(
		private GroupCart $groups,
		private RateLimits $limits,
		private Reorders $reorders,
	) {}

	/** The version that an edit of a group has to name now. Null when it is not in the cart. */
	public function version_of( string $group_id ): ?int {
		return ( GroupGraph::read( StoredCart::cart()->cart_contents )[ $group_id ] ?? null )?->version;
	}

	/**
	 * @param array<mixed> $input `op` and the fields of that operation, and nothing else. The selection is JSON text:
	 *                            decoded to arrays, an empty object could not be told from an empty list.
	 */
	public function run( array $input ): Outcome {
		if ( ! $this->limits->take( 'write', 'session ' . WC()->session->get_customer_id(), self::PER_MINUTE ) ) {
			return Outcome::refused( 'rate_limited' );
		}

		$operation = $input['op'] ?? null;
		$fields    = is_string( $operation ) ? self::FIELDS[ $operation ] ?? null : null;
		unset( $input['op'] );

		if ( null === $fields ) {
			return Outcome::refused( 'malformed_input', 'op' );
		}

		foreach ( array_diff_key( $input, $fields ) as $name => $value ) {
			return Outcome::refused( 'unexpected_property', (string) $name );
		}

		foreach ( $fields as $name => $type ) {
			if ( gettype( $input[ $name ] ?? null ) !== $type ) {
				return Outcome::refused( 'malformed_input', $name );
			}
		}

		return match ( $operation ) {
			'add'      => $this->add( $input['requestId'], $input['selection'], $input['quoteFingerprint'] ),
			'replace'  => $this->groups->replace( $input['requestId'], $input['groupId'], $input['groupVersion'], $input['selection'], $input['quoteFingerprint'] ),
			'quantity' => $this->groups->quantity( $input['requestId'], $input['groupId'], $input['groupVersion'], $input['quantity'] ),
			'remove'   => $this->groups->remove( $input['requestId'], $input['groupId'], $input['groupVersion'] ),
			'undo'     => $this->groups->undo( $input['requestId'], $input['groupId'] ),
			default    => $this->groups->accept( $input['requestId'], $input['groupId'], $input['groupVersion'], $input['quoteFingerprint'] ),
		};
	}

	private function add( string $request_id, string $selection, string $quote_fingerprint ): Outcome {
		$outcome = $this->groups->add( $request_id, $selection, $quote_fingerprint );

		// Also after a replay: the attempt before can have died between the two.
		if ( $outcome->is_done() ) {
			$this->reorders->settle( $request_id );
		}

		return $outcome;
	}
}
