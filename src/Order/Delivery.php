<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\ErrorText;
use Closure;
use Throwable;

/** How events about orders reach other plugins: from Action Scheduler, and again later when a listener fails. */
final class Delivery {
	public const GROUP = 'casoware-custom-choices';

	/** Seconds until the next attempt, after each one that failed. */
	private const DELAYS = array( MINUTE_IN_SECONDS, 10 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS, DAY_IN_SECONDS );

	/**
	 * Action Scheduler does not repeat an action that failed. So the next attempt is scheduled before this one, and
	 * taken back when it succeeds: that also covers a listener that ends the process.
	 *
	 * @param string           $action  Of Action Scheduler, which the number of the attempt is the last argument of.
	 * @param list<int|string> $about   The other arguments.
	 * @param int              $attempt From 1.
	 * @param Closure(): void  $tell    Calls the listeners.
	 * @throws Throwable When a listener does. Action Scheduler then shows the reason in its log.
	 */
	public static function attempt( string $action, array $about, int $attempt, Closure $tell ): void {
		$delay = self::DELAYS[ $attempt - 1 ] ?? null;
		$next  = array( ...$about, $attempt + 1 );

		if ( null !== $delay ) {
			as_schedule_single_action( Clock::now()->getTimestamp() + $delay, $action, $next, self::GROUP );
		}

		try {
			$tell();
		} catch ( Throwable $error ) {
			if ( null === $delay ) {
				wc_get_logger()->error( "A listener failed $attempt times for a product of order $about[0]. It will not be told again: " . ErrorText::of( $error ), array( 'source' => self::GROUP ) );
			}

			throw $error;
		}

		as_unschedule_action( $action, $next, self::GROUP );
	}

	/** A UUID that the event has in every attempt, made of what it is about. */
	public static function id( string $event, int|string ...$about ): string {
		$hash = hash( 'sha256', implode( ' ', array( $event, get_current_blog_id(), ...$about ) ) );

		// Version 8 is for IDs with a meaning of their own; the two characters after it say that it follows the standard.
		return implode( '-', array( substr( $hash, 0, 8 ), substr( $hash, 8, 4 ), '8' . substr( $hash, 13, 3 ), dechex( 8 + hexdec( $hash[16] ) % 4 ) . substr( $hash, 17, 3 ), substr( $hash, 20, 12 ) ) );
	}
}
