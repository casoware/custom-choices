<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

/** Which definitions a list shows, and in which order. */
final readonly class LibraryQuery {
	public const ORDERS = array( 'title', 'updated', 'priority' );

	/**
	 * @param DefinitionStatus|null $status   Null for every one that is not in the trash.
	 * @param string                $search   Part of the title or the key.
	 * @param string                $order_by One of ORDERS.
	 * @param int                   $page     From 1.
	 */
	public function __construct(
		public ?DefinitionStatus $status = null,
		public string $search = '',
		public string $order_by = 'updated',
		public bool $is_descending = true,
		public int $page = 1,
		public int $per_page = 20,
	) {}
}
