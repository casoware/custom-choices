<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

/** What a look at a part of the index found. */
final readonly class ReferencesReport {
	/**
	 * @param int|null     $next     Where the next part begins, null after the last one.
	 * @param list<string> $outdated Definitions whose entries differed from the published document, by key.
	 * @param list<string> $damaged  Definitions whose published document was changed in the database or is gone. Their
	 *                               hosts cannot be bought until somebody publishes or rolls back.
	 */
	public function __construct(
		public ?int $next,
		public array $outdated,
		public array $damaged,
	) {}
}
