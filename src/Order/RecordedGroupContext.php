<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

/**
 * Whether the code that runs now is a scheduled action. Nobody asked for it, so there is no one whose permission
 * could be checked, and no input that names an order of somebody else.
 */
final class RecordedGroupContext {
	private static bool $is_scheduled = false;

	public static function register(): void {
		add_action( 'action_scheduler_begin_execute', array( self::class, 'enter' ), PHP_INT_MIN, 0 );

		foreach ( array( 'action_scheduler_after_execute', 'action_scheduler_failed_execution' ) as $end ) {
			add_action( $end, array( self::class, 'leave' ), PHP_INT_MIN, 0 );
		}
	}

	public static function enter(): void {
		self::$is_scheduled = true;
	}

	public static function leave(): void {
		self::$is_scheduled = false;
	}

	public static function is_scheduled(): bool {
		return self::$is_scheduled;
	}
}
