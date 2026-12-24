<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

/** The right to do something alone for a while. Only Leases creates one. */
final readonly class Lease {
	/**
	 * @param string $owner Random; it tells this holder from every other one.
	 */
	public function __construct(
		public string $name,
		public string $owner,
	) {}
}
