<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** One line of a group: what was paid for its units, and when it is returned. */
final readonly class ScheduledLine {
	/**
	 * @param string $parent   Path of the line that it belongs to; empty for the host.
	 * @param bool   $per_host Whether every unit of the host has its share of the units.
	 * @param bool   $optional Whether the group is complete without it, so that staff can return it alone or keep it.
	 */
	public function __construct(
		public string $path,
		public string $parent,
		public int $units,
		public bool $per_host,
		public bool $optional,
		public Amounts $paid,
	) {}

	/** Charged once for the group, such as a setup: it stays until the last unit of what it belongs to is returned. */
	public function is_last(): bool {
		return ! $this->per_host && ! $this->optional;
	}
}
