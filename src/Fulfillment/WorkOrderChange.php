<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/** What a new revision of an order changed about one product in it. */
final readonly class WorkOrderChange {
	/**
	 * @param string    $build ID of the configured product that it belongs to. Empty for an ordinary item.
	 * @param string    $path  As in PickLine.
	 * @param string    $label As in PickLine. Empty as well when an older version stored the change.
	 * @param string    $host  Name of the main product that it is for. Empty for that product and an ordinary item.
	 * @param int|float $from  Units before. 0 when it is new.
	 * @param int|float $to    Units now. 0 when it is gone. The same as before when only its details changed.
	 */
	public function __construct(
		public string $build,
		public string $path,
		public string $label,
		public string $host,
		public string $name,
		public string $sku,
		public int|float $from,
		public int|float $to,
	) {}
}
