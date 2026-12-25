<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Diagnostics;

/** The result of one check. */
final readonly class Finding {
	public const GOOD        = 'good';
	public const RECOMMENDED = 'recommended';
	public const CRITICAL    = 'critical';

	/**
	 * @param string       $id      Such as `tables`.
	 * @param string       $status  GOOD, RECOMMENDED or CRITICAL.
	 * @param string       $title   Says the result.
	 * @param string       $text    What it means and what to do.
	 * @param list<string> $details IDs of definitions or products.
	 */
	public function __construct(
		public string $id,
		public string $status,
		public string $title,
		public string $text,
		public array $details = array(),
	) {}

	/**
	 * @return array{id: string, status: string, title: string, text: string, details: list<string>}
	 */
	public function to_array(): array {
		return get_object_vars( $this );
	}
}
