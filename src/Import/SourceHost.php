<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/** One product with dropdowns, as the source has it. */
final readonly class SourceHost {
	/**
	 * @param string            $sku            As a file has it; empty for this store.
	 * @param string            $format         `json` or `serialized`.
	 * @param string            $digest         Of the exact bytes.
	 * @param string            $content_digest Of what they say, in either format.
	 * @param int|null          $row            Of a file.
	 * @param list<SourceGroup> $groups         In the order of the source.
	 * @param list<Problem>     $problems
	 */
	public function __construct(
		public int $id,
		public string $sku,
		public string $format,
		public string $digest,
		public string $content_digest,
		public bool $excludes_global,
		public ?int $row,
		public array $groups,
		public array $problems,
	) {}
}
