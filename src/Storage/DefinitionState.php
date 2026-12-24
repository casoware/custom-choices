<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use InvalidArgumentException;
use JsonException;
use stdClass;

/** A definition together with what its texts in the database say about it. */
final readonly class DefinitionState {
	/**
	 * @param bool $has_changes          Whether the draft says something else than the published revision, or there is none.
	 * @param bool $is_draft_damaged     Whether the draft is no document that an editor could have stored.
	 * @param bool $is_published_damaged Whether the published revision is gone or was changed in the database.
	 * @param int  $revisions            Number of them.
	 */
	private function __construct(
		public StoredDefinition $stored,
		public bool $has_changes,
		public bool $is_draft_damaged,
		public bool $is_published_damaged,
		public int $revisions,
	) {}

	/**
	 * It takes the same number of statements for one as for a hundred.
	 *
	 * @return list<self> In the same order.
	 */
	public static function of( Revisions $revisions, StoredDefinition ...$definitions ): array {
		$published = array_filter( array_column( $definitions, 'published_revision', 'key' ), is_int( ... ) );
		$texts     = $revisions->texts( $published );
		$counts    = $revisions->counts( array_column( $definitions, 'id' ) );
		$found     = array();

		foreach ( $definitions as $stored ) {
			$text       = $texts[ $stored->key ] ?? null;
			$document   = (string) ( $text['document'] ?? '' );
			$is_damaged = null !== $stored->published_revision && ( null === $text || hash( 'sha256', $document ) !== $text['content_hash'] );
			$draft      = self::canonical( $stored );
			$is_same    = null !== $text && ! $is_damaged && $draft === $document;
			$found[]    = new self( $stored, ! $is_same, null === $draft, $is_damaged, $counts[ $stored->id ] ?? 0 );
		}

		return $found;
	}

	/**
	 * The draft in the form of a published document, with the number of the published revision.
	 *
	 * @return string|null Null when it is damaged.
	 */
	private static function canonical( StoredDefinition $stored ): ?string {
		try {
			$document = Json::decode( $stored->draft, null, DefinitionReader::MAX_DEPTH );
		} catch ( InvalidInput ) {
			return null;
		}

		$id = $document instanceof stdClass ? $document->id ?? null : null;

		if ( ! $document instanceof stdClass || $id !== $stored->key ) {
			return null;
		}

		if ( null !== $stored->published_revision ) {
			$document->revision = $stored->published_revision;
		}

		try {
			return Json::canonical( $document );
		} catch ( InvalidArgumentException | JsonException ) {
			// An unfinished draft can hold a fraction, which no published document has.
			return '';
		}
	}
}
