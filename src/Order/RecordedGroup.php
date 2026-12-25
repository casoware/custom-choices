<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

/**
 * What other plugins get to know about a configured product in an order. This is a public contract with a version of
 * its own: the snapshot behind it can change, this cannot.
 *
 * | Key                             | Content                                                                      |
 * |---------------------------------|------------------------------------------------------------------------------|
 * | version                         | 1. A new key does not raise it; a changed or removed one does.               |
 * | order_id, group_id              |                                                                              |
 * | group_revision                  | One more after every edit in the cart                                        |
 * | lines                           | The main product first, each with what follows                               |
 * | lines.path, role                | Place in the build, unique; `host`, or what the product is there             |
 * | lines.item_id                   | Of the order item as it is now; null when staff removed it                   |
 * | lines.product_id, variation_id, attributes, sku, name | As they were ordered; variation_id is null without one |
 * | lines.units                     | As they were ordered. Refunds are not counted                                |
 * | lines.fulfillment               | `installed`, `loose` or `virtual`; null for the main product                 |
 * | answers                         | `path`, `label`, `type`, `outcome`, `value`, `labels`, without private ones  |
 */
final readonly class RecordedGroup {
	public const VERSION = 1;

	public function __construct( private SnapshotRepository $snapshots ) {}

	/**
	 * For a scheduled action, which works for nobody in particular, and for whoever may read the order otherwise.
	 *
	 * @return array<string, mixed>|null Null when there is none, or none for this user.
	 */
	public function get( int $order_id, string $group_id ): ?array {
		$order    = wc_get_order( $order_id );
		$snapshot = match ( true ) {
			false === $order                      => null,
			RecordedGroupContext::is_scheduled() => $this->snapshots->read( $order, $group_id ),
			default                               => $this->snapshots->for_user( $order_id, $group_id ),
		};

		if ( false === $order || null === $snapshot ) {
			return null;
		}

		$items = $this->snapshots->items( $order )[ $group_id ] ?? array();
		$lines = array();

		foreach ( $snapshot->lines() as $path => $line ) {
			// An ordinary item of the order, which says nothing about this build.
			if ( $line['independent'] ) {
				continue;
			}

			$lines[] = array(
				'path'         => $path,
				'role'         => $line['role'],
				'item_id'      => isset( $items[ $path ] ) ? $items[ $path ]->get_id() : null,
				'product_id'   => $line['product']['productId'],
				'variation_id' => $line['product']['variationId'] ?? null,
				'attributes'   => $line['product']['attributes'] ?? array(),
				'sku'          => $line['product']['effectiveSku'],
				'name'         => $line['name'],
				'units'        => $line['units'],
				'fulfillment'  => $line['fulfillment'] ?? null,
			);
		}

		return array(
			'version'        => self::VERSION,
			'order_id'       => $order_id,
			'group_id'       => $group_id,
			'group_revision' => $snapshot->group_revision(),
			'lines'          => $lines,
			'answers'        => $snapshot->public_answers(),
		);
	}
}
