<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

use DateTimeImmutable;

/**
 * The only source of time in the plugin. Tests can hold it still.
 */
final class Clock {
	private static ?DateTimeImmutable $fixed = null;

	/** The current time in UTC, in whole seconds. */
	public static function now(): DateTimeImmutable {
		return self::$fixed ?? new DateTimeImmutable( '@' . time() );
	}

	/** Hold the clock at a moment, or let it run again with null. */
	public static function fix( ?DateTimeImmutable $moment ): void {
		self::$fixed = null === $moment ? null : new DateTimeImmutable( '@' . $moment->getTimestamp() );
	}
}
