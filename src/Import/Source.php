<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/** Where the dropdowns come from, and the products that have some. */
final readonly class Source {
	public const STORE = 'store';
	public const FILE  = 'csv';

	/**
	 * @param string                 $format STORE or FILE.
	 * @param string                 $name   Of the file; empty for this store.
	 * @param string                 $digest Of the file; empty for this store, where every host has its own.
	 * @param array<int, SourceHost> $hosts  By product ID, ascending.
	 * @param int                    $total  Products with dropdowns, also when only some of them are here.
	 */
	public function __construct(
		public string $format,
		public string $name,
		public string $digest,
		public array $hosts,
		public int $total,
	) {}
}
