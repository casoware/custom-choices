<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Diagnostics;

use Casoware\CustomChoices\Settings;
use WC_Log_Levels;

/**
 * What the plugin writes to the log of WooCommerce, source `casoware-custom-choices`: only what the settings ask for,
 * and with an ID that all entries of one request share. The ID says nothing about the shopper.
 */
final class Log {
	public const SOURCE = 'casoware-custom-choices';

	private static ?string $request = null;

	public static function register(): void {
		// Last, so that nobody else has to expect that an entry is gone.
		add_filter( 'woocommerce_logger_log_message', static fn( mixed $message, mixed $level, mixed $context = array() ): mixed => is_array( $context ) && self::SOURCE === ( $context['source'] ?? null ) ? self::entry( (string) $message, (string) $level ) : $message, PHP_INT_MAX, 3 );
	}

	/** @return string|null Null for an entry that nobody asked for. */
	private static function entry( string $message, string $level ): ?string {
		if ( WC_Log_Levels::get_level_severity( $level ) < WC_Log_Levels::get_level_severity( Settings::load()->log_level ) ) {
			return null;
		}

		// A database repeats a part of the statement, which can hold what somebody wrote.
		return preg_replace( "/\\b(near|entry|value:?) '.*'/s", "$1 '...'", $message ) . ' [' . self::request() . ']';
	}

	private static function request(): string {
		return self::$request ??= bin2hex( random_bytes( 4 ) );
	}
}
