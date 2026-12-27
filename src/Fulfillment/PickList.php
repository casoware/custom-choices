<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Order\Completeness;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Order\LineAnswers;
use Casoware\CustomChoices\Order\Snapshot;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Closure;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WP_Term;

/**
 * Reads what has to be picked and built for an order.
 *
 * | Question                                | Who answers it                                                          |
 * |-----------------------------------------|-------------------------------------------------------------------------|
 * | Which items, and how many units         | The items of the order as they are now, less the units that the refunds |
 * |                                         | of WooCommerce returned                                                 |
 * | What a part is for, and the answers     | The record of the purchase, never a definition of today                 |
 * | Whether a part of a build is goods      | The parcels in the record: a service, or a container that is only       |
 * |                                         | shown, is in none                                                       |
 * | Whether any other item is goods         | Its product. A deleted one counts as goods                              |
 *
 * Whatever is different between the order and the record is said in a note.
 */
final readonly class PickList {
	/** Outcome of a question that was not answered. */
	private const OMITTED = 'omitted';

	/** Metadata of the order with the record of a group, whose ID follows. See SnapshotRepository. */
	private const SNAPSHOT = '_cwchoice_snapshot_';

	/**
	 * @param (Closure(WC_Order): list<string>)|null $open_refunds IDs of the builds with a refund that nobody has settled.
	 */
	public function __construct( private SnapshotRepository $snapshots, private ?Closure $open_refunds = null ) {}

	public function of( WC_Order $order ): OrderSheet {
		$returned = Returned::of( $order );
		$records  = array();
		$items    = array();
		$all      = array();
		$lines    = array();
		$builds   = array();
		$notes    = array();

		foreach ( $order->get_items() as $item ) {
			$group = ItemMeta::of( $item )?->group;

			if ( $item instanceof WC_Order_Item_Product ) {
				$items[] = array( $item, $group );
			}

			if ( null !== $group && ! array_key_exists( $group, $records ) ) {
				$records[ $group ] = Record::of( $this->snapshots->read( $order, $group ) );
			}
		}

		$hosts = array();

		foreach ( $records as $group => $record ) {
			$hosts[ $group ] = self::plain( $record->lines[ Group::HOST ]['name'] ?? '' );
		}

		foreach ( $items as list( $item, $group ) ) {
			if ( null !== $group && Group::HOST === ItemMeta::of( $item )?->path ) {
				$hosts[ $group ] = self::plain( $item->get_name() );
			}
		}

		foreach ( $items as list( $item, $group ) ) {
			$line  = self::line( $item, $returned, null === $group ? null : $records[ $group ], $hosts[ $group ?? '' ] ?? '' );
			$all[] = $line;

			if ( null !== $group ) {
				$builds[ $group ][] = $line;
			}

			if ( $line->is_goods && $line->units > 0 ) {
				$lines[] = $line;
			}

			if ( $line->lacks_parts && $line->units > 0 ) {
				$notes[] = self::title( $line ) . ': ' . Completeness::text();
			}

			if ( $line->is_goods && $line->returned > 0 ) {
				/* translators: 1: name of a product, 2: number of units. */
				$notes[] = sprintf( __( 'Refunded and not on this list: %1$s × %2$s', 'casoware-custom-choices' ), self::title( $line ), Units::text( $line->returned ) );
			}
		}

		$unnamed = array_map( self::unnamed( ... ), $returned->unnamed );
		$made    = array();

		foreach ( $builds as $group => $parts ) {
			$differences = self::differences( $parts, $records[ $group ], $hosts[ $group ] );
			$made[]      = self::build( (string) $group, $parts, $records[ $group ], $hosts[ $group ], array( ...$differences, ...self::refunds( $parts ), ...$unnamed ) );

			array_push( $notes, ...$differences );
		}

		foreach ( $this->snapshots_without_items( $order, $records ) as $snapshot ) {
			$name = Record::of( $snapshot )->lines[ Group::HOST ]['name'] ?? $snapshot->group_id();
			/* translators: %s: name of a configured product. */
			$notes[] = sprintf( __( 'No longer in this order, with all its parts: %s', 'casoware-custom-choices' ), self::plain( $name ) );
		}

		array_push( $notes, ...self::money( $all ), ...$unnamed );

		if ( array() === $lines ) {
			$notes[] = __( 'There is nothing to pick for this order.', 'casoware-custom-choices' );
		}

		return new OrderSheet( (string) $order->get_order_number(), $order->get_date_created(), $order->get_status(), $lines, $made, $notes, open_refunds: null === $this->open_refunds ? array() : ( $this->open_refunds )( $order ) );
	}

	/** Whether a configured product was bought with the order, also when staff have taken it out since. */
	public function has_builds( WC_Order $order ): bool {
		return array() !== $this->snapshots->all( $order );
	}

	private static function line( WC_Order_Item_Product $item, Returned $returned, ?Record $record, string $host ): PickLine {
		$meta     = ItemMeta::of( $item );
		$recorded = $record->lines[ $meta->path ?? '' ] ?? null;
		$ids      = Completeness::ids( $item );
		// For a deleted variation, the item gives its main product, which has another SKU.
		$product = $ids[1] === $item->get_variation_id() ? $item->get_product() : null;
		$product = $product instanceof WC_Product ? $product : null;
		$back    = $returned->units[ $item->get_id() ] ?? 0;
		$sku_now = null === $product ? '' : $product->get_sku();
		$details = null === $meta || null !== $record ? self::details( $item ) : self::stored( $item, $product );

		// Another product in its place has nothing to do with the record, and stays another one when it is deleted.
		$is_same = null !== $recorded && ! Completeness::is_replaced( $item, $recorded['product'] );
		$sku     = $is_same ? $recorded['product']['effectiveSku'] : $sku_now;

		if ( $sku !== $sku_now && '' !== $sku_now ) {
			/* translators: %s: SKU of a product. */
			$details[] = sprintf( __( 'SKU now: %s', 'casoware-custom-choices' ), $sku_now );
		}

		if ( Completeness::lacks_parts( $item ) ) {
			$details[] = Completeness::text();
		}

		if ( null === $product && '' === $sku ) {
			$details[] = __( 'The product was deleted, and its SKU is not known.', 'casoware-custom-choices' );
		}

		return new PickLine(
			$meta->group ?? '',
			$meta->path ?? '',
			$recorded['role'] ?? $meta->role ?? '',
			$recorded['label'] ?? '',
			null === $meta || Group::HOST === $meta->path ? '' : $host,
			null === $record || null === $recorded ? null : $record->snapshot->supply( $recorded['path'] ),
			$is_same ? $recorded['product']['productId'] : $ids[0],
			$is_same ? $recorded['product']['variationId'] ?? 0 : $ids[1],
			$sku,
			self::plain( $item->get_name() ),
			$details,
			max( 0, Units::of( (float) $item->get_quantity() - $back ) ),
			$back,
			isset( $returned->money[ $item->get_id() ] ),
			$is_same ? isset( $record->packed[ $recorded['path'] ] ) : null === $product || ! $product->is_virtual(),
			null !== $product && $product->has_dimensions() ? html_entity_decode( wc_format_dimensions( $product->get_dimensions( false ) ), ENT_QUOTES, 'UTF-8' ) : '',
			self::mark( $item, $meta, null === $record || null === $recorded ? array() : array( $is_same ? $sku : '', $record->snapshot->package( $recorded['path'] ), $record->snapshot->supply( $recorded['path'] ) ) ),
			null !== $product && $product->has_dimensions() ? array_map( strval( ... ), array_intersect_key( $product->get_dimensions( false ), array_flip( array( 'length', 'width', 'height' ) ) ) ) : null,
			$is_same ? self::package( $record->snapshot, $recorded['path'] ) : null,
			$is_same && Group::HOST === $recorded['path'] ? $record->container : null,
			Completeness::lacks_parts( $item )
		);
	}

	/** In which parcel a part of a build travels. Empty for none. */
	private static function package( Snapshot $snapshot, string $path ): ?string {
		$own = $snapshot->package( $path );

		// A virtual product that is installed is no goods, and still a part of what it is in.
		return '' === $own && 'installed' === $snapshot->supply( $path ) ? $snapshot->package( Group::HOST ) : $own;
	}

	/**
	 * Only what is stored with the order: a new SKU, a translation or a deleted product change nothing about it.
	 *
	 * @param list<string|null> $recorded What the purchase says about it: SKU, parcel and how it is supplied.
	 */
	private static function mark( WC_Order_Item_Product $item, ?ItemMeta $meta, array $recorded ): string {
		$notes   = array();
		$answers = LineAnswers::of( $item );

		foreach ( $item->get_meta_data() as $note ) {
			// The answers of the purchase never change, and the item stays the same with and without them.
			if ( ! str_starts_with( (string) $note->key, '_' ) && is_scalar( $note->value ) && ! in_array( $note, $answers, true ) ) {
				$notes[] = array( (string) $note->key, (string) $note->value );
			}
		}

		sort( $notes );

		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					// As they are stored: the item itself says 0 for a deleted product.
					(int) wc_get_order_item_meta( $item->get_id(), '_product_id' ),
					(int) wc_get_order_item_meta( $item->get_id(), '_variation_id' ),
					$recorded,
					$item->get_name( 'edit' ),
					$meta->revision ?? 0,
					$notes,
				),
				JSON_INVALID_UTF8_SUBSTITUTE
			)
		);
	}

	/**
	 * @param non-empty-list<PickLine> $parts
	 * @param list<string>             $notes
	 */
	private static function build( string $group, array $parts, ?Record $record, string $host, array $notes ): Build {
		$is_host  = static fn( PickLine $part ): bool => Group::HOST === $part->path;
		$quantity = Units::of( array_sum( array_column( array_filter( $parts, $is_host ), 'units' ) ) );
		$finished = $record->lines[ Group::HOST ]['units'] ?? 0;
		$each     = array();
		$answers  = array();

		foreach ( $record->lines ?? array() as $path => $line ) {
			if ( ( $line['perHost'] ?? false ) && $finished > 0 && 0 === ( $line['units'] % $finished ) ) {
				$each[ $path ] = intdiv( $line['units'], $finished );
			}
		}

		foreach ( $record->answers ?? array() as $answer ) {
			$owner     = Group::owner_of( $answer['path'] );
			$is_public = false === ( $answer['private'] ?? true );
			$answers[] = new BuildAnswer(
				Group::HOST === $owner ? '' : self::plain( $record->lines[ $owner ]['name'] ?? '' ),
				$answer['label'],
				$record->snapshot->text( $answer ),
				self::OMITTED !== $answer['outcome'],
				$answer['codes'],
				$answer['instructions'],
				! $is_public,
				$answer['erased'] ?? false,
				$answer['path']
			);
		}

		foreach ( $record->apart ?? array() as $name => $units ) {
			/* translators: 1: name of a product, 2: number of units. */
			$notes[] = sprintf( __( 'Chosen as an item of its own: %1$s × %2$d', 'casoware-custom-choices' ), self::plain( (string) $name ), $units );
		}

		// The items of an order can be in any order after somebody edited it.
		usort( $parts, static fn( PickLine $a, PickLine $b ): int => $is_host( $b ) <=> $is_host( $a ) );

		return new Build( $group, null !== $record, $record->definition ?? '', $record->locale ?? '', $host, $quantity, $parts, $each, $answers, $notes );
	}

	/**
	 * What somebody changed in the order after the purchase.
	 *
	 * @param list<PickLine> $parts
	 * @return list<string>
	 */
	private static function differences( array $parts, ?Record $record, string $host ): array {
		if ( null === $record ) {
			/* translators: %s: name of a product. */
			return array( sprintf( __( 'The recorded choices of "%s" cannot be read. They are damaged, or a newer version of Custom Choices stored them. This list has the items of the order only: check it before you pack.', 'casoware-custom-choices' ), $host ) );
		}

		$found = array();

		foreach ( $record->lines as $path => $recorded ) {
			$name = self::plain( $recorded['name'] );
			$own  = array_values( array_filter( $parts, static fn( PickLine $part ): bool => $part->path === $path ) );

			if ( array() === $own ) {
				/* translators: %s: name of a product. */
				$found[] = sprintf( __( 'No longer in this order: %s', 'casoware-custom-choices' ), $name );
				continue;
			}

			$units = Units::of( array_sum( array_map( static fn( PickLine $part ): int|float => $part->units + $part->returned, $own ) ) );

			if ( $units !== $recorded['units'] ) {
				/* translators: 1: name of a product, 2: number of units that were bought, 3: number of units that are in the order now. */
				$found[] = sprintf( __( 'Changed after the purchase: %1$s, bought %2$s, now %3$s', 'casoware-custom-choices' ), $name, Units::text( $recorded['units'] ), Units::text( $units ) );
			}

			$bought = array( $recorded['product']['productId'], $recorded['product']['variationId'] ?? 0 );

			foreach ( $own as $part ) {
				if ( array( $part->product_id, $part->variation_id ) !== $bought ) {
					/* translators: 1: name of the product that was bought, 2: name of the product that is in the order now. */
					$found[] = sprintf( __( 'Changed after the purchase: %1$s was bought, now it is %2$s', 'casoware-custom-choices' ), $name, self::title( $part ) );
				}
			}
		}

		foreach ( $parts as $part ) {
			if ( ! isset( $record->lines[ $part->path ] ) ) {
				/* translators: 1: name of a product, 2: name of the configured product. */
				$found[] = sprintf( __( 'Not in the recorded choices of %2$s: %1$s', 'casoware-custom-choices' ), self::title( $part ), $host );
			}
		}

		return $found;
	}

	/**
	 * What was refunded of a build.
	 *
	 * @param list<PickLine> $parts
	 * @return list<string>
	 */
	private static function refunds( array $parts ): array {
		$found = array();

		if ( 0 === count( array_filter( $parts, static fn( PickLine $part ): bool => $part->units > 0 ) ) ) {
			return array( __( 'Do not build this: all of it was refunded.', 'casoware-custom-choices' ) );
		}

		foreach ( $parts as $part ) {
			if ( $part->returned > 0 ) {
				/* translators: 1: name of a product, 2: number of refunded units, 3: number of units that were bought. */
				$found[] = sprintf( __( 'Refunded: %1$s, %2$s of %3$s', 'casoware-custom-choices' ), self::title( $part ), Units::text( $part->returned ), Units::text( Units::of( $part->units + $part->returned ) ) );
			}
		}

		return array( ...$found, ...self::money( $parts ) );
	}

	/**
	 * Refunds of money leave the units as they are: it can be for a scratch, or for all of it.
	 *
	 * @param list<PickLine> $lines
	 * @return list<string>
	 */
	private static function money( array $lines ): array {
		$names = array_map( self::title( ... ), array_filter( $lines, static fn( PickLine $line ): bool => $line->has_money && $line->units > 0 ) );

		/* translators: %s: list of products. */
		return array() === $names ? array() : array( sprintf( __( 'Money was refunded, but no unit. Check whether these are still wanted: %s', 'casoware-custom-choices' ), implode( ', ', array_unique( $names ) ) ) );
	}

	/**
	 * Of configured products that somebody removed as a whole.
	 *
	 * @param array<string, Record|null> $present By group.
	 * @return list<Snapshot>
	 */
	private function snapshots_without_items( WC_Order $order, array $present ): array {
		$gone = array();

		foreach ( $order->get_meta_data() as $meta ) {
			$group    = str_starts_with( (string) $meta->key, self::SNAPSHOT ) ? substr( (string) $meta->key, strlen( self::SNAPSHOT ) ) : '';
			$snapshot = '' === $group || array_key_exists( $group, $present ) ? null : $this->snapshots->read( $order, $group );

			if ( null !== $snapshot ) {
				$gone[] = $snapshot;
			}
		}

		return $gone;
	}

	private static function unnamed( int $refund_id ): string {
		/* translators: %s: number of a refund. */
		return sprintf( __( 'Refund #%s returned money and does not say for what. Check whether everything is still wanted.', 'casoware-custom-choices' ), $refund_id );
	}

	/** Name and SKU. */
	private static function title( PickLine $line ): string {
		return '' === $line->sku ? $line->name : "$line->name ($line->sku)";
	}

	/**
	 * What WooCommerce and other extensions noted at the item, such as the attributes of a variation.
	 *
	 * @return list<string>
	 */
	private static function details( WC_Order_Item_Product $item ): array {
		$details = array();

		// All of it: the name can have the attributes, too, but in the language of the customer.
		foreach ( $item->get_formatted_meta_data( '_', true ) as $id => $entry ) {
			// Answers of the customer are added there without being stored, and belong on the build sheet.
			if ( is_int( $id ) ) {
				$details[] = self::plain( (string) $entry->display_key ) . ': ' . self::plain( (string) $entry->display_value );
			}
		}

		return $details;
	}

	/**
	 * The same without asking anybody: whoever shows a damaged record may fail.
	 *
	 * @return list<string>
	 */
	private static function stored( WC_Order_Item_Product $item, ?WC_Product $product ): array {
		$details = array();

		foreach ( $item->get_meta_data() as $meta ) {
			$key  = (string) $meta->key;
			$term = taxonomy_exists( $key ) && is_string( $meta->value ) ? get_term_by( 'slug', $meta->value, $key ) : null;

			if ( ! str_starts_with( $key, '_' ) && is_scalar( $meta->value ) ) {
				$details[] = self::plain( wc_attribute_label( $key, $product ) ) . ': ' . self::plain( $term instanceof WP_Term ? $term->name : (string) $meta->value );
			}
		}

		return $details;
	}

	/** Names can have markup. A `<` that is none, as in "for cables < 5 mm", stays. */
	private static function plain( string $html ): string {
		return trim( html_entity_decode( wp_strip_all_tags( wp_kses_post( $html ) ), ENT_QUOTES, 'UTF-8' ) );
	}
}
