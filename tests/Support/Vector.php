<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Selection;
use PHPUnit\Framework\Assert;
use stdClass;

/**
 * One acceptance case with its patches applied. Everything is synthetic.
 */
final readonly class Vector {
	/**
	 * @param string                          $suite       `builder` or `choice`.
	 * @param string|null                     $channel     Of a case that is repeated for several channels.
	 * @param list<stdClass>                  $inputs      As submitted. Most are selections; see the case.
	 * @param array<string, stdClass>         $documents   Definitions by `id@revision`.
	 * @param array<int, array<string,mixed>> $catalog     Products by ID, before the first action.
	 * @param array<string, mixed>            $legacy      Source rows of the dropdown importer.
	 * @param array<string, mixed>            $context     Arrangements of the test, without the patches.
	 * @param list<string|stdClass>           $actions     Empty for one commit.
	 * @param array<string, mixed>            $expect      Compared by key; other keys are not asserted.
	 */
	public function __construct(
		public string $id,
		public string $title,
		public string $suite,
		public ?string $channel,
		public array $inputs,
		public array $documents,
		public array $catalog,
		public array $legacy,
		public array $context,
		public array $actions,
		public array $expect,
	) {}

	/**
	 * Name of the data set: it starts with the case ID.
	 */
	public function name(): string {
		return "{$this->id} {$this->title}" . ( null === $this->channel ? '' : " ({$this->channel})" );
	}

	/**
	 * @return array<string, Definition>
	 */
	public function definitions(): array {
		return array_map( Definition::from_data( ... ), $this->documents );
	}

	/**
	 * @return list<Selection>
	 */
	public function selections(): array {
		return array_map( Selection::from_data( ... ), $this->inputs );
	}

	/**
	 * The definition that a `publishRevision` action publishes.
	 */
	public function published( stdClass $publish_revision ): Definition {
		foreach ( $this->documents as $document ) {
			if ( $document->id === $publish_revision->definition ) {
				$next           = Vectors::patch( $document, $publish_revision->ops );
				$next->revision = $publish_revision->revision;

				return Definition::from_data( $next );
			}
		}

		Assert::fail( "{$this->id}: no definition {$publish_revision->definition}" );
	}
}
