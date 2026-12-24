<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Quote\CartRows;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\Group;
use WC_Order_Item_Product;
use WC_Session_Handler;

/**
 * Gate Q02 on the stored rows: every field of the rows of the other build and of a retail adapter, as they are in the
 * session, including what the Store API leaves out, stays the same through what happens to the first build.
 */
#[Group( 'Q02' )]
final class IdentityTest extends StoreTestCase {
	public function test_two_builds_and_a_retail_adapter_keep_every_field(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->act_as( 'customer' );
		$first  = LiveCart::add( Selections::cable( 2, array( 'label' => 'ONE' ) ) );
		$second = LiveCart::add( Selections::cable( 2, array( 'label' => 'TWO' ) ) );
		WC()->cart->add_to_cart( 300, 1 );
		$this->next_request();
		$before = $this->others( $second->id );
		$this->assertCount( 6, $before['rows'], 'Five rows of the build and the adapter' );
		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );

		$edited = Selections::cable( 2, array( 'label' => 'THREE' ), false );
		$this->assertTrue( LiveCart::groups()->replace( 'request-edit', $first->id, 1, $edited, LiveCart::fingerprint( $edited, $first->id ) )->is_done() );
		$this->assert_others( $before, $second->id, 'after the edit' );
		$this->assertCount( 4, LiveCart::rows()[ $first->id ] );

		$this->next_request();
		$this->assert_others( $before, $second->id, 'in the next request' );

		// The session ends, and the cart that is saved with the account comes back.
		$session = WC()->session;
		$this->assertInstanceOf( WC_Session_Handler::class, $session );
		$session->destroy_session();
		update_user_meta( get_current_user_id(), '_woocommerce_load_saved_cart_after_login', 1 );
		$this->next_request();
		$this->assert_others( $before, $second->id, 'from the saved cart' );

		$this->assertTrue( LiveCart::groups()->remove( 'request-remove', $first->id, 2 )->is_done() );
		$this->assertArrayNotHasKey( $first->id, LiveCart::rows() );
		$this->assert_others( $before, $second->id, 'after the removal' );

		$this->assertTrue( LiveCart::groups()->undo( 'request-undo', $first->id )->is_done() );
		$this->assertCount( 4, LiveCart::rows()[ $first->id ] );
		$this->next_request();
		$this->assert_others( $before, $second->id, 'after the undo' );

		$answer = $this->submit_block_checkout();
		$this->assertSame( 200, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$this->assert_order_keeps( $before['rows'], $second->id );
	}

	/**
	 * @return array{rows: array<string, array<string, mixed>>, group: array<string, mixed>}
	 */
	private function others( string $second ): array {
		$rows = array_filter(
			WC()->cart->get_cart_for_session(),
			static fn( array $row ): bool => CartRows::group_of( $row ) === $second || ( null === CartRows::group_of( $row ) && 300 === $row['product_id'] )
		);
		ksort( $rows );
		$group = get_object_vars( LiveCart::groups()->groups()[ $second ] );
		// The evaluation is made anew in every request; what it finds is compared, not the object.
		$group['assessment'] = LiveCart::groups()->groups()[ $second ]->state()->value;

		return array(
			'rows'  => $rows,
			'group' => $group,
		);
	}

	/**
	 * @param array{rows: array<string, array<string, mixed>>, group: array<string, mixed>} $before
	 */
	private function assert_others( array $before, string $second, string $when ): void {
		$this->assertSame( $before, $this->others( $second ), $when );
	}

	/**
	 * @param array<string, array<string, mixed>> $rows Of the second build and the adapter.
	 */
	private function assert_order_keeps( array $rows, string $second ): void {
		$orders = $this->placed_orders();
		$this->assertCount( 1, $orders );
		$items = array();

		foreach ( $orders[0]->get_items() as $item ) {
			$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
			$mark = $item->get_meta( '_cwchoice_group' );

			if ( '' === $mark ? 300 === $item->get_product_id() : $mark['group'] === $second ) {
				$items[] = array( $item->get_product_id(), $item->get_variation_id(), $item->get_quantity(), LiveCart::minor( $item->get_subtotal() ), LiveCart::minor( $item->get_total() ), LiveCart::minor( $item->get_total_tax() ) );
			}
		}

		$expected = array_values(
			array_map(
				static fn( array $row ): array => array( $row['product_id'], $row['variation_id'], $row['quantity'], LiveCart::minor( $row['line_subtotal'] ), LiveCart::minor( $row['line_total'] ), LiveCart::minor( $row['line_tax'] ) ),
				$rows
			)
		);
		sort( $items );
		sort( $expected );
		$this->assertSame( $expected, $items );
	}
}
