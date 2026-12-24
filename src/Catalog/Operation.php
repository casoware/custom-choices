<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** One of the three ways to put a definition in force, as its author asks for it. */
final readonly class Operation {
	/**
	 * @param string   $kind              `publish`, `rollback` or `resume`.
	 * @param int      $lock_version      That the author has seen.
	 * @param int|null $expected_revision Published revision that the author has seen, null for none. Not for `resume`.
	 * @param int|null $to_revision       For a rollback.
	 */
	private function __construct(
		public string $kind,
		public string $key,
		public int $lock_version,
		public ?int $expected_revision = null,
		public ?int $to_revision = null,
	) {}

	/** Put the draft in force as a new revision. */
	public static function publish( string $key, int $lock_version, ?int $expected_revision ): self {
		return new self( 'publish', $key, $lock_version, $expected_revision );
	}

	/** Put the content of an older revision in force as a new one. */
	public static function rollback( string $key, int $lock_version, int $expected_revision, int $to_revision ): self {
		return new self( 'rollback', $key, $lock_version, $expected_revision, $to_revision );
	}

	/** End a pause. */
	public static function resume( string $key, int $lock_version ): self {
		return new self( 'resume', $key, $lock_version );
	}
}
