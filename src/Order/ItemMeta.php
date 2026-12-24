<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use WC_Order_Item;

/**
 * What ties an order item to its group. Everything else about the item is that of an ordinary one, so reports, the
 * REST API and exports need to know nothing about it.
 */
final readonly class ItemMeta {
	public const KEY = '_cwchoice_group';

	/**
	 * @param string $path     Place in the group; see Snapshot::lines().
	 * @param string $role     What the item is in the group.
	 * @param int    $revision Of the group.
	 */
	public function __construct(
		public string $group,
		public string $path,
		public string $role,
		public int $revision,
	) {}

	/**
	 * @return self|null Null for an ordinary item.
	 */
	public static function of( WC_Order_Item $item ): ?self {
		$meta = $item->get_meta( self::KEY );

		return is_array( $meta ) && is_string( $meta['group'] ?? null ) && is_string( $meta['path'] ?? null )
			? new self( $meta['group'], $meta['path'], (string) ( $meta['role'] ?? '' ), (int) ( $meta['revision'] ?? 0 ) )
			: null;
	}

	/** The item is stored together with its order. */
	public function write( WC_Order_Item $item ): void {
		$item->update_meta_data( self::KEY, get_object_vars( $this ) );
	}
}
