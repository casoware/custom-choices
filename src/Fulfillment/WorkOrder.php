<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use Casoware\CustomChoices\Order\RecordedGroupContext;
use Casoware\CustomChoices\Order\SnapshotRepository;
use WC_Order;

/**
 * What to pick and to build for one order as data, for the REST API and for other plugins. This is a public contract
 * with a version of its own. It has what the pick list and the build sheets have, and like them no price and nothing
 * about the customer except the answers.
 *
 * Whoever may only see pick lists does not get it: it is for whoever may edit the order, and for scheduled actions,
 * which work for nobody in particular.
 */
final readonly class WorkOrder {
	/** A new key does not raise it; a changed or removed one does. */
	public const VERSION = 1;

	public function __construct( private PickOrders $orders ) {}

	/** Who may edit orders is told when there is none; everybody else gets the same answer for each ID. */
	public static function is_allowed( int $order_id ): bool {
		$order = wc_get_order( $order_id );

		return RecordedGroupContext::is_scheduled() || ( $order instanceof WC_Order ? current_user_can( 'edit_shop_order', $order_id ) : current_user_can( 'edit_shop_orders' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}

	/**
	 * To be called when it is allowed.
	 *
	 * @return array<string, mixed>|Unlisted|null Null when the revision could not be found out: ask again later.
	 */
	public function get( int $order_id ): array|Unlisted|null {
		foreach ( $this->orders->sheets( array( $order_id ) ) as $sheet ) {
			if ( $sheet instanceof Unlisted ) {
				return $sheet;
			}

			return null === $sheet->revision ? null : self::data( $order_id, $sheet );
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function data( int $order_id, OrderSheet $sheet ): array {
		$changes = array();

		foreach ( $sheet->changes as $revision => $entries ) {
			foreach ( $entries as $change ) {
				$changes[] = array(
					'revision'  => $revision,
					'buildId'   => self::text( $change->build ),
					'path'      => self::text( $change->path ),
					'sku'       => $change->sku,
					'name'      => $change->name,
					'fromUnits' => $change->from,
					'toUnits'   => $change->to,
				);
			}
		}

		return array(
			'version'       => self::VERSION,
			'orderId'       => $order_id,
			'orderNumber'   => $sheet->number,
			'status'        => $sheet->status,
			'revision'      => $sheet->revision,
			'changes'       => $changes,
			'dimensionUnit' => (string) get_option( 'woocommerce_dimension_unit' ),
			'items'         => array_map( self::part( ... ), $sheet->lines ),
			'builds'        => array_map( self::build( ... ), $sheet->builds ),
			'notes'         => $sheet->notes,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function build( Build $build ): array {
		// The order screen shows them to the same people.
		$is_private = ! RecordedGroupContext::is_scheduled() && ! SnapshotRepository::is_staff();

		return array(
			'id'         => $build->id,
			'definition' => $build->definition,
			'locale'     => $build->locale,
			'name'       => $build->name,
			'units'      => $build->quantity,
			'isRecorded' => $build->is_known,
			'container'  => self::container( $build ),
			'parts'      => array_map(
				static fn( PickLine $part ): array => self::part( $part ) + array(
					'unitsEach' => $build->each[ $part->path ] ?? null,
					'package'   => '' === $part->package ? 'none' : $part->package,
				),
				$build->parts
			),
			'answers'    => array_map(
				// Codes and instructions tell what was answered.
				static fn( BuildAnswer $answer ): array => array(
					'path'         => $answer->path,
					'label'        => $answer->label,
					'text'         => $answer->is_answered && ! ( $answer->is_private && $is_private ) ? $answer->text : null,
					'codes'        => $answer->is_private && $is_private ? array() : $answer->codes,
					'instructions' => $answer->is_private && $is_private ? array() : $answer->instructions,
					'isPrivate'    => $answer->is_private,
					'isErased'     => $answer->is_erased,
				),
				$build->answers
			),
			'notes'      => $build->notes,
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function container( Build $build ): ?array {
		$container = array_values( array_filter( array_column( $build->parts, 'container' ) ) )[0] ?? null;

		return null === $container ? null : array(
			'unitsOrdered'  => $container->units,
			'gramsOrdered'  => $container->grams,
			'millimeters'   => null === $container->size ? null : array_combine( array( 'length', 'width', 'height' ), $container->size ),
			'shippingClass' => null === $container->shipping_class ? null : array(
				'id'   => $container->shipping_class,
				'name' => self::text( $container->shipping_class_name() ),
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function part( PickLine $line ): array {
		return array(
			'buildId'     => self::text( $line->build ),
			'path'        => self::text( $line->path ),
			'role'        => self::text( $line->role ),
			'label'       => self::text( $line->label ),
			'productId'   => $line->product_id,
			'variationId' => 0 === $line->variation_id ? null : $line->variation_id,
			'sku'         => $line->sku,
			'name'        => $line->name,
			'details'     => $line->details,
			'units'       => $line->units,
			'fulfillment' => $line->fulfillment,
			'dimensions'  => null === $line->dimensions ? null : array_map( self::text( ... ), $line->dimensions ),
		);
	}

	/** Nothing is null, so that nobody has to compare texts. */
	private static function text( string $text ): ?string {
		return '' === $text ? null : $text;
	}
}
