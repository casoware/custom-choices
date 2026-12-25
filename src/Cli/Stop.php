<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use RuntimeException;

/** A command ends without what was asked for. The code is what a script sees. */
final class Stop extends RuntimeException {
	public const FAILURE  = 1;
	public const INVALID  = 2;
	public const CONFLICT = 3;

	/** To write and publish definitions. */
	public const MANAGE = 'cwchoice_manage';

	/**
	 * @param int                  $exit  FAILURE, INVALID or CONFLICT.
	 * @param string               $error Short name for scripts.
	 * @param array<string, mixed> $data  Such as `issues`.
	 */
	public function __construct( public readonly int $exit, public readonly string $error, string $message, public readonly array $data = array() ) {
		parent::__construct( $message );
	}

	public static function invalid( string $message ): self {
		return new self( self::INVALID, 'invalid_argument', $message );
	}

	/** @throws self When the user of --user lacks a capability. */
	public static function without( string $capability ): void {
		self::unless( current_user_can( $capability ) ); // phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Named by the caller.
	}

	/** @throws self When the user may not do it. */
	public static function unless( bool $is_allowed ): void {
		if ( ! $is_allowed ) {
			throw new self( self::FAILURE, 'not_allowed', 'This command needs a user who may do that. Name one with --user=<login>.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
		}
	}
}
