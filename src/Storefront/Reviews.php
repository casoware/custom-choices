<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\Reorders;
use Casoware\CustomChoices\Clock;

/**
 * What a shopper without JavaScript submitted, between the form and the confirmation of its price. It is kept in the
 * WooCommerce session, so the token in the address is worth nothing to anyone else.
 *
 * @phpstan-type Review array{product: int, selection: string, group: string|null, version: int, request: string, messages: list<string>, again: string, is_first: bool, shown?: list<string>|null, expires: int}
 */
final class Reviews {
	private const KEY = 'cwchoice_reviews';

	private const LIFETIME = 15 * MINUTE_IN_SECONDS;

	/** One for each open tab. */
	private const MAX = 5;

	/**
	 * @param string|null  $group    ID of the group in the cart that the selection replaces.
	 * @param int          $version  Of that group.
	 * @param list<string> $messages Why an earlier confirmation was refused.
	 * @param string|null  $request  ID of an earlier confirmation that this one repeats.
	 * @param string       $again    ID in Reorders of the earlier build that this repeats; empty when it is none.
	 * @param bool         $is_first Whether the shopper has yet to see how it differs from that one.
	 * @param list<string>|null $shown What FormRenderer has shown when it was chosen, see there.
	 * @return string The token.
	 */
	public function keep( Submission $submission, ?string $group, int $version, array $messages = array(), ?string $request = null, string $again = '', bool $is_first = false, ?array $shown = null ): string {
		$token  = bin2hex( random_bytes( 16 ) );
		$review = array(
			'product'   => $submission->host_id(),
			'selection' => $submission->json(),
			'group'     => $group,
			'version'   => $version,
			// The confirmation is one operation, however often the browser sends it.
			'request'   => $request ?? ( '' === $again ? '' : Reorders::prefix( $again ) ) . wp_generate_uuid4(),
			'messages'  => $messages,
			'again'     => $again,
			'is_first'  => $is_first,
			'shown'     => $shown,
			'expires'   => Clock::now()->getTimestamp() + self::LIFETIME,
		);

		WC()->session->set( self::KEY, array_slice( $this->all(), 1 - self::MAX, null, true ) + array( $token => $review ) );

		return $token;
	}

	/**
	 * @return Review|null
	 */
	public function find( string $token ): ?array {
		return $this->all()[ $token ] ?? null;
	}

	/**
	 * @return array<string, Review> By token, oldest first.
	 */
	private function all(): array {
		$stored = WC()->session->get( self::KEY );
		$now    = Clock::now()->getTimestamp();

		return is_array( $stored ) ? array_filter( $stored, static fn( array $review ): bool => $review['expires'] > $now ) : array();
	}
}
