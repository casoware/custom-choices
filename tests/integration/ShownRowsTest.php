<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Coupon;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;

/** Whether a shopper sees a part as a choice or as an item changes nothing that is charged or taken from the stock. */
final class ShownRowsTest extends StoreTestCase {
	use PlacesOrders;

	/** Product, whom it is counted for, and how it is supplied. */
	private const PARTS = array(
		'length' => array( 600, 'host', 'virtual' ),
		'sleeve' => array( 601, 'host', 'installed' ),
		'setup'  => array( 602, 'group', 'virtual' ),
	);

	#[DataProvider( 'channels' )]
	public function test_choices_cost_the_same_as_the_same_products_as_items( string $channel ): void {
		$this->patch_catalog( array( 601 => array( 'stock' => 20 ) ) );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'seventh' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( '7' );
		$coupon->save();

		$fields = array();
		$slots  = array();
		$picked = array();

		foreach ( self::PARTS as $id => list( $product, $per, $fulfillment ) ) {
			$part     = array(
				'price'       => array( 'mode' => 'catalog' ),
				'fulfillment' => $fulfillment,
			);
			$fields[] = array(
				'id'       => $id,
				'kind'     => 'field',
				'type'     => 'toggle',
				'label'    => $id,
				'required' => false,
				'bindings' => array(
					$part + array(
						'role'      => $id,
						'productId' => $product,
						'units'     => array(
							'per'   => $per,
							'count' => 1,
						),
					),
				),
			);
			$slots[]  = $part + array(
				'id'       => $id,
				'kind'     => 'slot',
				'label'    => $id,
				'required' => false,
				'source'   => array( 'products' => array( array( 'productId' => $product ) ) ),
				'select'   => array(
					'min' => 0,
					'max' => 1,
				),
				'units'    => array(
					'per'     => $per,
					'min'     => 1,
					'max'     => 1,
					'step'    => 1,
					'default' => 1,
				),
				'link'     => 'linked',
			);
			$picked[] = array(
				'path'      => $id,
				'productId' => $product,
				'units'     => 1,
			);
		}

		$choices = $this->buy( $channel, 'cable@7', $fields, array_fill_keys( array_keys( self::PARTS ), true ), array() );
		$items   = $this->buy( $channel, 'cable@8', $slots, array(), $picked );
		$own     = $this->buy( $channel, 'cable@9', array_map( static fn( array $field ): array => $field + array( 'shownAs' => 'item' ), $fields ), array_fill_keys( array_keys( self::PARTS ), true ), array() );

		$this->assertSame( array( array( 4, 0, 0, 0 ), array( 4, 0, 0, 0 ) ), $choices['shown'], 'The main product stands for all' );
		$this->assertSame( array( array( 1, 1, 1, 1 ), array( 1, 1, 1, 1 ) ), $items['shown'] );
		$this->assertSame( $items['charged'], $choices['charged'] );
		$this->assertSame( $items, $own, 'The question shows them as items' );
	}

	/**
	 * Three cables with every part and a coupon, from the cart to the order.
	 *
	 * @param list<array<string, mixed>> $nodes
	 * @param array<string, bool>        $answers
	 * @param list<array<string, mixed>> $picked
	 * @return array{shown: list<list<int>>, charged: array<string, mixed>}
	 */
	private function buy( string $channel, string $key, array $nodes, array $answers, array $picked ): array {
		$change = array( 'nodes' => $nodes );
		'cable@7' === $key ? DefinitionStore::publish( $key, $change ) : DefinitionStore::publish_next( 'cable@7', $change );
		$this->next_request();
		LiveCart::add(
			(string) wp_json_encode(
				array(
					'hostId'             => 100,
					'variationId'        => 101,
					'attributes'         => array( 'pa_finish' => 'black' ),
					'quantity'           => 3,
					'definitionRevision' => $key,
					'answers'            => (object) $answers,
					'choices'            => $picked,
				)
			)
		);
		$this->assertTrue( WC()->cart->apply_coupon( 'seventh' ) );
		wc_clear_notices();
		$this->next_request();
		WC()->cart->calculate_totals();

		$rows  = array_values( WC()->cart->get_cart() );
		$cart  = array(
			'total' => WC()->cart->get_total( 'edit' ),
			'taxes' => WC()->cart->get_taxes(),
			'rows'  => array_map( static fn( array $row ): array => array( $row['data']->get_id(), $row['quantity'], $row['line_subtotal'], $row['line_total'], $row['line_tax_data'] ), $rows ),
		);
		$shown = array_map( static fn( array $row ): int => count( cwchoice_shown_rows( $row ) ), $rows );
		$order = $this->place( $channel );
		$items = array_filter( array_values( $order->get_items() ), static fn( WC_Order_Item $item ): bool => $item instanceof WC_Order_Item_Product );
		$taxes = array_filter( array_values( $order->get_items( 'tax' ) ), static fn( WC_Order_Item $item ): bool => $item instanceof WC_Order_Item_Tax );

		return array(
			'shown'   => array( $shown, array_map( static fn( WC_Order_Item $item ): int => count( cwchoice_shown_rows( $item ) ), $items ) ),
			'charged' => array(
				'cart'  => $cart,
				'total' => $order->get_total(),
				'taxes' => array_map( static fn( WC_Order_Item_Tax $tax ): array => array( $tax->get_tax_total(), $tax->get_shipping_tax_total() ), $taxes ),
				'items' => array_map( static fn( WC_Order_Item_Product $item ): array => array( $item->get_variation_id() ?: $item->get_product_id(), $item->get_quantity(), $item->get_subtotal(), $item->get_total(), $item->get_taxes() ), $items ), // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
				'stock' => $this->reduced_stock( $order ),
			),
		);
	}
}
