<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\StoredDefinition;

/** Where a product stands, read from the database and not from what somebody remembers. */
final readonly class HostState {
	/** Nobody has approved anything, or the approval is not carried out yet. */
	public const OPEN     = 'open';
	public const APPROVED = 'approved';

	/** The definition is there and in force nowhere. */
	public const APPLIED = 'applied';

	/** The definition sells the options; the old ones are put aside. */
	public const ACTIVE = 'active';

	/** Switched, but somebody has taken the definition out of force. Nobody sells the options. */
	public const PAUSED = 'paused';

	/** Switched, and there are old dropdowns again. Both may charge. */
	public const CONFLICT = 'conflict';

	/** A switch was interrupted. */
	public const UNFINISHED = 'unfinished';

	/**
	 * @param list<array{id: int, text: string}> $legacy     Rows of metadata with dropdowns that are not empty.
	 * @param list<array{id: int, text: string}> $empty      The same without any.
	 * @param list<array{id: int, text: string}> $backup     Rows that were put aside.
	 */
	public function __construct(
		public HostRecord $record,
		public array $legacy,
		public array $empty,
		public array $backup,
		public ?StoredDefinition $definition,
	) {}

	public function is_published(): bool {
		return DefinitionStatus::Published === $this->definition?->status;
	}

	/** Whether the old dropdowns are put aside, or there never were any in this store. */
	public function is_switched(): bool {
		return null !== $this->record->active || array() !== $this->backup;
	}

	/** Whether somebody has changed the draft since the import stored it. */
	public function has_edited_draft(): bool {
		return $this->record->is_applied() && null !== $this->definition && Switchover::content_hash( $this->definition->draft ) !== $this->record->applied['document'];
	}

	public function status(): string {
		return match ( true ) {
			null !== $this->record->pending                                                           => self::UNFINISHED,
			$this->is_switched()                                                                      => $this->switched(),
			$this->record->is_applied() && null !== $this->definition                                 => self::APPLIED,
			null !== $this->record->approval                                                          => self::APPROVED,
			default                                                                                   => self::OPEN,
		};
	}

	private function switched(): string {
		return match ( true ) {
			array() !== $this->legacy => self::CONFLICT,
			$this->is_published()     => self::ACTIVE,
			default                   => self::PAUSED,
		};
	}
}
