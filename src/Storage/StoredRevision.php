<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use DateTimeImmutable;

/** What is known about a revision beside its document. */
final readonly class StoredRevision {
	/**
	 * @param int $author User ID, 0 for the command line and scheduled actions.
	 */
	public function __construct(
		public int $revision,
		public int $schema_version,
		public string $content_hash,
		public int $author,
		public DateTimeImmutable $created_at,
	) {}
}
