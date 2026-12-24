<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Storage\OutlinePlace;
use stdClass;

/** What a definition has to do with one product, in its draft, in its published revision, or in both. */
final readonly class UsedIn {
	/**
	 * @param list<array{OutlinePlace, bool, bool}> $places   Where the product is offered or added, whether the draft says so, and whether the published revision does.
	 * @param bool                                  $has_more Whether there are more places.
	 * @param list<array{stdClass, bool, bool}>     $targets  Targets that reach the product as a host, with the same two facts.
	 * @param list<stdClass>                        $hosts    Targets of the published revision, empty without one.
	 */
	public function __construct(
		public LibraryItem $item,
		public array $places,
		public bool $has_more,
		public array $targets,
		public array $hosts,
	) {}
}
