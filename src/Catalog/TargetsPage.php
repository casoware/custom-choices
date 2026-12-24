<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** Some of the hosts that a change concerns. */
final readonly class TargetsPage {
	/**
	 * @param list<HostChange> $hosts By product; a product comes before its variations.
	 * @param int|null         $next  Where the next page begins, null after the last one.
	 */
	public function __construct(
		public array $hosts,
		public ?int $next,
	) {}
}
