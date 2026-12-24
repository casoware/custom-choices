<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/** One entry of a dropdown, as the source has it. */
final readonly class SourceOption {
	/**
	 * @param int    $index      Zero-based position in the source.
	 * @param string $label      Exactly as stored.
	 * @param string $price      Decimal text, or empty.
	 * @param string $price_type Such as `quantity_based`; empty when the source names none.
	 * @param string $image      ID of an attachment, or empty.
	 */
	public function __construct(
		public int $index,
		public string $label,
		public string $price,
		public string $price_type,
		public bool $is_visible,
		public string $image,
	) {}

	/** Whether the option costs something. */
	public function is_paid(): bool {
		return 1 === preg_match( '/[1-9]/', $this->price );
	}
}
