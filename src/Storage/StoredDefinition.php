<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use DateTimeImmutable;

/**
 * One row of the definitions, as it was when it was read.
 */
final readonly class StoredDefinition {
	/**
	 * @param string   $key                The ID in the document.
	 * @param string   $preset             Of the published revision, or of the draft while there is none. Empty when an unfinished draft has none.
	 * @param int      $priority           From the same document as the preset.
	 * @param int|null $published_revision Kept while the definition is paused or in the trash.
	 * @param string   $draft              JSON as the editor sent it; it may be unfinished.
	 * @param int      $lock_version       Send it back with a change; it rises with every one.
	 * @param int      $owner              User ID.
	 * @param int      $updated_by         User ID of the last change, 0 when nobody is known.
	 */
	public function __construct(
		public int $id,
		public string $key,
		public string $title,
		public string $preset,
		public DefinitionStatus $status,
		public int $priority,
		public ?int $published_revision,
		public string $draft,
		public int $lock_version,
		public int $owner,
		public DateTimeImmutable $created_at,
		public DateTimeImmutable $updated_at,
		public int $updated_by,
	) {}

	/**
	 * @param array<string, string|null> $row
	 */
	public static function from_row( array $row ): self {
		return new self(
			(int) $row['id'],
			(string) $row['definition_key'],
			(string) $row['title'],
			(string) $row['preset'],
			DefinitionStatus::from( (string) $row['status'] ),
			(int) $row['priority'],
			null === $row['published_revision'] ? null : (int) $row['published_revision'],
			(string) $row['draft'],
			(int) $row['lock_version'],
			(int) $row['owner'],
			Database::moment( (string) $row['created_at'] ),
			Database::moment( (string) $row['updated_at'] ),
			(int) $row['updated_by']
		);
	}
}
