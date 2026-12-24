<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

/**
 * Vectors with a real cart: every amount is read from what WooCommerce charges. Which vectors run is in the manifest.
 *
 * Each case runs three times in a fresh store: with the service alone, through the form without JavaScript, and through
 * the Store API. All three have to meet the vector, and to leave the same cart and the same plans.
 */
#[Group( 'Q05a' )]
final class GroupCartVectorsTest extends StoreTestCase {
	use PlacesOrders;

	private Vector $vector;
	private Channel $channel;

	/** @var list<string> */
	private array $selections;

	/** @var array<string, StoredDefinition> By ID of the document. */
	private array $stored = array();

	/** @var array<string, string> Group ID by the name in the vector. */
	private array $names = array();

	/** @var array<string, array<mixed>> Rows and answers of a group right after its commit. */
	private array $committed = array();

	private ?Answer $answer = null;

	/** @var array<string, list<array{string, int, int, int}>> Ordinary rows that a commit added beside its group, like those of LiveCart::rows(). */
	private array $separate = array();

	/** Rows, retail rows, coupons and totals before the last step. */
	private string $before = '';

	/** @var array<string, int|bool> Results taken during the steps. */
	private array $counts = array();

	/** @var list<string> Results that were compared during the steps, because a paid cart is empty. */
	private array $compared = array();

	#[DataProvider( 'vectors' )]
	public function test_a_vector_in_the_cart_of_the_store( Vector $vector ): void {
		$expected = $this->run_with( $vector, new ServiceChannel() );
		$this->start_over();
		$classic = $this->run_with( $vector, new ClassicChannel( $this->capture( ... ), fn() => $this->next_request() ) );
		$this->start_over();
		$store_api = $this->run_with( $vector, new StoreApiChannel( $this->rest( ... ) ) );

		$this->assertSame( $expected, $store_api, 'Store API' );
		$this->assertSame( $expected, $classic, 'Form without JavaScript' );
	}

	/** The store, the shopper and this case as they were at the beginning. */
	private function start_over(): void {
		$this->tearDown();
		$this->setUp();

		$this->stored    = array();
		$this->names     = array();
		$this->committed = array();
		$this->separate  = array();
		$this->counts    = array();
		$this->compared  = array();
		$this->answer    = null;
	}

	/**
	 * @return array<string, mixed> Everything that has to be the same in every channel.
	 */
	private function run_with( Vector $vector, Channel $channel ): array {
		$this->vector     = $vector;
		$this->channel    = $channel;
		$this->selections = array_map( Json::canonical( ... ), $vector->inputs );
		$this->patch_catalog( $vector->catalog );

		foreach ( $this->documents() as $key ) {
			$this->stored[ strtok( $key, '@' ) ] = DefinitionStore::publish( $key, get_object_vars( $vector->documents[ $key ] ) );
		}

		foreach ( ( $vector->context['existingDemand'] ?? array() ) + ( $vector->context['existingRetail'] ?? array() ) as $id => $units ) {
			$this->add_retail( $id, $units );
		}

		if ( isset( $vector->context['simulateFailure'] ) ) {
			$this->assertSame( 'afterHostBeforeOffer', $vector->context['simulateFailure'] );
			$this->use_double( 'fail_add', '300' );
		}

		foreach ( array() === $vector->actions ? array( 'commit' ) : $vector->actions as $action ) {
			$this->before = $this->state();

			if ( is_string( $action ) ) {
				$this->step( $action );
			} else {
				$this->change( $action );
			}

			if ( null !== $this->answer && ! $this->answer->is_done() ) {
				break;
			}
		}

		$error = array_intersect_key( $vector->expect, array_flip( array( 'error', 'path', 'owner', 'httpStatus' ) ) );

		if ( array() === $error ) {
			$this->assertSame( array(), $this->answer?->messages );
		} else {
			$this->assertNotSame( array(), $this->answer?->messages );

			if ( null !== $this->answer->issues ) {
				$actual = array_intersect_key( $this->answer->issues[0] + array( 'httpStatus' => $this->answer->status ), $error );
				ksort( $error );
				ksort( $actual );
				$this->assertSame( $error, $actual );
			}

			$this->assertSame( $this->before, $this->state(), 'A refused step leaves the cart as it was' );

			$this->next_request();
			$this->assertSame( $this->before, $this->state(), 'Nothing of it was stored either' );
		}

		foreach ( array_diff_key( $vector->expect, $error, array_flip( $this->compared ) ) as $key => $expected ) {
			$this->assert_result( $key, $expected );
		}

		$plans = array();

		foreach ( $this->names as $name => $id ) {
			$group          = LiveCart::groups()->groups()[ $id ] ?? null;
			$plans[ $name ] = null === $group ? null : array( LiveCart::rows()[ $id ], json_decode( $group->selection, true ), (string) wp_json_encode( LiveCart::quotes()->again( $group->selection, $id )->plan?->to_array() ) );
		}

		$result = array(
			'messages' => $this->answer->messages,
			'plans'    => $plans,
			'retail'   => LiveCart::retail(),
			'totals'   => WC()->cart->get_totals(),
		);

		// The step "pay" has placed the order already, and left an empty cart.
		if ( array() === $error && in_array( 'checkout', $vector->actions, true ) && ! in_array( 'pay', $vector->actions, true ) ) {
			$this->assert_order_like_cart( $vector->expect['demand'] ?? null );
		}

		return $result;
	}

	/**
	 * From the cart to the stored order, the only one. What is in the cart was compared with the vector already.
	 *
	 * @param array<int, int>|null $demand Of the vector.
	 */
	private function assert_order_like_cart( ?array $demand ): void {
		$groups = LiveCart::groups()->groups();
		$rows   = LiveCart::rows();
		$order  = $this->place( $this->channel instanceof ClassicChannel ? 'classic checkout' : 'Store API' );
		$stored = new SnapshotRepository();

		$this->assertCount( 1, $this->placed_orders() );
		$this->assertNotSame( array(), $groups );
		$this->assertSame( $rows, array_map( self::rows( ... ), $stored->items( $order ) ) );

		foreach ( $groups as $id => $group ) {
			$this->assertEquals( json_decode( $group->selection, true ), $stored->read( $order, $id )?->data['selection'] );
		}

		if ( null !== $demand ) {
			ksort( $demand );
			$this->assertSame( $demand, $this->reduced_stock( $order ) );
		}
	}

	/**
	 * @return array<string, array{Vector}>
	 */
	public static function vectors(): array {
		return Vectors::for_test( 'tests/integration/GroupCartVectorsTest.php::test_a_vector_in_the_cart_of_the_store' );
	}

	/**
	 * The documents in force that the case needs. An expired revision is submitted against the current one.
	 *
	 * @return list<string>
	 */
	private function documents(): array {
		$ids = array_unique( array_map( static fn( stdClass $input ): string => strtok( $input->definitionRevision, '@' ), $this->vector->inputs ) );

		return array_values( array_filter( array_keys( $this->vector->documents ), static fn( string $key ): bool => in_array( strtok( $key, '@' ), $ids, true ) && 'cable@6' !== $key ) );
	}

	private function add_retail( int $id, int $units ): void {
		// Some of these products are only sold with choices; the case is about their stock.
		$row = $this->vector->catalog[ $id ];

		if ( 'variable' === ( $row['type'] ?? null ) ) {
			$variation = (int) array_key_first( array_filter( $this->vector->catalog, static fn( array $other ): bool => ( $other['parent'] ?? null ) === $id ) );
			$key       = WC()->cart->generate_cart_id( $id, $variation );
			$contents  = WC()->cart->get_cart_contents();

			$contents[ $key ] = array(
				'key'          => $key,
				'product_id'   => $id,
				'variation_id' => $variation,
				'variation'    => array_combine( array_map( static fn( string $axis ): string => "attribute_$axis", array_keys( $this->vector->catalog[ $variation ]['attributes'] ) ), array_values( $this->vector->catalog[ $variation ]['attributes'] ) ),
				'quantity'     => $units,
				'data'         => wc_get_product( $variation ),
				'data_hash'    => wc_get_cart_item_data_hash( wc_get_product( $variation ) ),
			);
			WC()->cart->set_cart_contents( $contents );
			WC()->cart->calculate_totals();
			do_action( 'woocommerce_set_cart_cookies', true );
		} else {
			$this->assertIsString( WC()->cart->add_to_cart( $id, $units ) );
		}

		$this->next_request();
		$this->assertSame( $units, array_sum( LiveCart::retail() ) );
	}

	private function step( string $action ): void {
		[ $name, $argument ] = array( ...explode( ':', $action ), null );

		switch ( $name ) {
			case 'commit':
				$this->commit( $argument ?? 'A' );
				break;
			case 'quote':
				$this->channel->quote( 'A', $this->selections[0] );
				break;
			case 'commitOldQuote':
				$this->answer = $this->channel->commit( 'A' );
				break;
			case 'recalculate':
				WC()->cart->calculate_totals();
				$this->assertSame( $this->before, $this->state() );
				break;
			case 'restore':
				$this->next_request();
				break;
			case 'openHost':
				$form = $this->form( (int) $argument );
				$this->assertNotSame( array(), $form );
				$this->counts['selectableOnHost'] = isset( $form['sleeve'] ) && $form['sleeve']['enabled'];
				break;
			case 'refresh':
				$this->next_request();
				$this->assertNotSame( array(), $this->form( $this->vector->inputs[0]->hostId ) );
				break;
			case 'checkDiscovery':
				$this->discover( (int) $argument );
				break;
			case 'checkout':
				$this->next_request();

				if ( isset( $this->vector->expect['checkoutBlocked'] ) ) {
					$this->answer = $this->blocked_checkout();
					break;
				}

				do_action( 'woocommerce_check_cart_items' );
				$this->assertSame( array(), wc_get_notices() );

				foreach ( LiveCart::groups()->groups() as $group ) {
					$this->assertSame( GroupState::Ok, $group->state() );
				}

				WC()->cart->calculate_totals();
				$this->next_request();
				break;
			case 'pay':
				$this->pay();
				break;
			case 'remove':
				$this->assertSame( 'host', $argument );
				WC()->cart->remove_cart_item( LiveCart::key( $this->names['A'], 'host' ) );
				$this->counts['remainingGroupRows']     = count( array_merge( ...array_values( LiveCart::rows() ) ) );
				$this->counts['remainingComponentRows'] = count( WC()->cart->get_cart() );
				$this->next_request();
				break;
			case 'detach':
				$row          = WC()->cart->get_cart_item( LiveCart::key( $this->names['A'], (string) $argument ) );
				$this->answer = $this->channel->choose(
					$this->names['A'],
					(object) array(
						'path'        => $argument,
						'productId'   => $row['product_id'],
						'units'       => $row['quantity'],
						'independent' => true,
					)
				);
				break;
			case 'undo':
				$this->answer                 = $this->channel->undo( $this->names['A'] );
				$this->counts['restoredRows'] = count( LiveCart::rows()[ $this->names['A'] ] );
				$this->assertSame( $this->committed['A'], $this->facts( 'A' ) );
				break;
			default:
				$this->fail( "No action $action" );
		}
	}

	/**
	 * What a visitor sees on the page of a host.
	 *
	 * @return array<string, array<string, mixed>> Controls by path.
	 */
	private function form( int $host ): array {
		$response = $this->rest( 'GET', "/casoware-custom-choices/v1/products/$host/form" );
		$this->assertSame( 200, $response->get_status() );

		return array_column( $response->get_data()['controls'], null, 'path' );
	}

	/** Look for a product as a visitor and as the person who chooses products for a definition. */
	private function discover( int $id ): void {
		$this->counts['publicProductStatus']         = $this->rest( 'GET', "/wc/store/v1/products/$id" )->get_status();
		$this->counts['publicCollectionsContain601'] = in_array( $id, array_column( $this->rest( 'GET', "/wc/store/v1/products?include[]=$id&catalog_visibility=any" )->get_data(), 'id' ), true );

		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->counts['authorizedPickerContains601'] = in_array( $id, array_column( $this->rest( 'GET', "/wc/v3/products?search=SLEEVE&include[]=$id" )->get_data(), 'id' ), true );
		wp_set_current_user( 0 );
	}

	/** Both checkouts say why, and nobody has paid. */
	private function blocked_checkout(): Answer {
		$message = $this->submit_classic_checkout( 'cod' );
		$this->assertSame( 'failure', $message['result'] );
		wc_clear_notices();

		$reason = LiveCart::groups()->groups()[ $this->names['A'] ]->assessment?->reason;
		$this->assertStringContainsString( esc_html( $reason->messages()[0] ), $message['messages'] );

		// WooCommerce looks at the stock of the rows first and then names its own reason; the group has ours.
		$cart = $this->rest( 'GET', '/wc/store/v1/cart' )->get_data();
		$this->assertNotSame( array(), $cart['errors'] );
		$this->assertSame( array( $this->vector->expect['error'] ), array_column( ( (array) $cart['extensions'] )['casoware-custom-choices']['groups'][0]['issues'], 'error' ) );
		$this->assertSame( 409, $this->submit_block_checkout()->get_status() );
		$this->assertSame( array(), $this->placed_orders() );
		$this->counts['checkoutBlocked'] = true;

		return new Answer( $reason->messages(), $reason->details(), $reason->http_status() );
	}

	/** Place the order. What the vector expects of the cart has to hold before. */
	private function pay(): void {
		$expected = array_diff_key( $this->vector->expect, array( 'decrement601' => 0 ) );

		foreach ( $expected as $key => $value ) {
			$this->assert_result( $key, $value );
			$this->compared[] = $key;
		}

		$ids    = array( 601, ...array_keys( $this->vector->expect['demand'] ) );
		$before = array_map( static fn( int $id ): int => (int) get_post_meta( $id, '_stock', true ), array_combine( $ids, $ids ) );
		$this->assert_order_like_cart( $this->vector->expect['demand'] );
		$this->next_request();
		$this->assertSame( array(), WC()->cart->get_cart() );
		$taken = array_map( static fn( int $id ): int => $before[ $id ] - (int) get_post_meta( $id, '_stock', true ), array_combine( $ids, $ids ) );

		$this->counts['decrement601'] = $taken[601];
		$this->assertSame( $this->vector->expect['demand'], array_filter( array_replace( $this->vector->expect['demand'], $taken ) ) );
	}

	private function commit( string $name ): void {
		$ids = array_keys( LiveCart::groups()->groups() );

		// A second time, the same submission arrives again.
		if ( ! isset( $this->names[ $name ] ) ) {
			$this->channel->quote( $name, $this->selections[ 'B' === $name ? 1 : 0 ] ?? $this->selections[0] );
		}

		$retail       = LiveCart::retail();
		$plan         = LiveCart::quotes()->quote( $this->selections[ 'B' === $name ? 1 : 0 ] ?? $this->selections[0] )->plan;
		$this->answer = $this->channel->commit( $name );
		$new          = array_values( array_diff( array_keys( LiveCart::groups()->groups() ), $ids ) );

		if ( $this->answer->is_done() ) {
			$this->assertCount( isset( $this->names[ $name ] ) ? 0 : 1, $new );
			$this->names[ $name ]    ??= $new[0];
			$this->committed[ $name ]  = $this->facts( $name );
			$this->separate[ $name ] ??= $this->separate_rows( $plan, $retail );
			$this->assertStringContainsString( '"definitionRevision":"' . $this->vector->inputs[0]->definitionRevision . '"', LiveCart::groups()->groups()[ $this->names[ $name ] ]->selection );
		} else {
			$this->assertSame( array(), $new );
		}
	}

	private function change( stdClass $action ): void {
		foreach ( get_object_vars( $action ) as $name => $value ) {
			$group = LiveCart::groups()->groups()[ $this->names[ explode( ':', $name )[1] ?? 'A' ] ?? '' ] ?? null;

			switch ( explode( ':', $name )[0] ) {
				case 'changeActive':
					$this->patch_catalog( array_map( static fn( int $active ): array => array( 'active' => $active ), get_object_vars( $value ) ) );
					break;
				case 'updateCatalog':
					$this->patch_catalog( json_decode( (string) wp_json_encode( $value ), true ) );
					break;
				case 'publishRevision':
					$published = $this->vector->published( $value );
					$stored    = $this->stored[ $published->id ];
					$draft     = DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, $published->canonical_json() );
					DefinitionStore::open()->publish( $stored->key, $draft->lock_version, $published->revision - 1 );
					break;
				case 'editQuantity':
					$this->answer = $this->channel->quantity( $group->id, $value );
					break;
				case 'edit':
					$this->answer = $this->channel->edit( $group->id, $value );
					$this->assertSame( $group->version + 1, LiveCart::groups()->groups()[ $group->id ]->version );
					break;
				default:
					$this->fail( "No action $name" );
			}
		}
	}

	private function assert_result( string $key, mixed $expected ): void {
		$rows   = array_filter( array_map( static fn( string $id ): array => LiveCart::rows()[ $id ] ?? array(), $this->names ) );
		$linked = array_column( $rows['A'] ?? array(), 0 );

		foreach ( $rows as $name => $own ) {
			$rows[ $name ] = array( ...$own, ...$this->separate[ $name ] );
		}

		$groups = LiveCart::groups()->groups();
		$first  = $groups[ $this->names['A'] ?? '' ] ?? null;
		$actual = match ( $key ) {
			'unchanged'         => $this->before === $this->state(),
			'newSubtotal'       => LiveCart::quotes()->quote( $this->selections[0] )->plan?->subtotal,
			'groups'            => count( $groups ),
			'addedRows'         => count( WC()->cart->get_cart() ) - count( json_decode( $this->before, true )[0] ),
			'cartSubtotal'      => LiveCart::minor( WC()->cart->get_subtotal() ),
			'retailLineAmount'  => $this->retail_amount(),
			'preCouponSubtotal' => LiveCart::minor( WC()->cart->get_subtotal() ) - $this->retail_amount(),
			'groupSubtotals'    => array_map( static fn( array $group ): int => array_sum( array_column( $group, 3 ) ), $rows ),
			'cartDemand'        => $this->demand( array_map( static fn( array $row ): array => array( '', $row['variation_id'] ?: $row['product_id'], $row['quantity'], 0 ), array_values( WC()->cart->get_cart() ) ) ), // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			'linkedPaths'       => array_values( array_diff( $linked, array( 'host' ) ) ),
			'independentPaths'  => array_column( $this->separate['A'], 0 ),
			'demand'            => $this->demand( array_merge( ...array_values( $rows ) ) ),
			'lines',
			'linesPerGroup'     => array_column( $rows['A'], 3, 0 ),
			'rows'              => array_values( array_unique( array_values( $rows ), SORT_REGULAR ) ),
			'fulfillment'       => array_filter( array_map( static fn( Line $line ): ?string => $line->fulfillment?->value, array_column( LiveCart::quotes()->again( (string) $first?->selection, (string) $first?->id )->plan->lines ?? array(), null, 'path' ) ) ),
			'identity'          => array_intersect_key( $this->identities(), $expected ),
			'answers'           => (array) json_decode( (string) $first?->selection, true )['answers'],
			'definitionRevision' => json_decode( (string) $first?->selection )->definitionRevision,
			'unchangedGroups'   => array_keys( array_filter( $this->committed, fn( array $facts, string $name ): bool => $facts === $this->facts( $name ), ARRAY_FILTER_USE_BOTH ) ),
			'remainingGroupRows' => $this->counts[ $key ] ?? count( $rows['A'] ),
			'remainingComponentRows',
			'restoredRows',
			'checkoutBlocked',
			'decrement601',
			'publicProductStatus',
			'publicCollectionsContain601',
			'authorizedPickerContains601',
			'selectableOnHost'  => $this->counts[ $key ],
			default             => $this->fail( "Nothing compares $key" ),
		};

		if ( 'rows' === $key ) {
			$expected = array( $expected );
		}

		if ( is_array( $expected ) && ! array_is_list( $expected ) ) {
			ksort( $expected );
			ksort( $actual );
		}

		$this->assertSame( $expected, $actual, $key );
	}

	/**
	 * Units by owner of the stock, of the rows whose stock is counted.
	 *
	 * @param list<array{string, int, float|int, int}> $rows
	 * @return array<int, int>
	 */
	private function demand( array $rows ): array {
		$demand = array();

		foreach ( $rows as list( , $id, $units ) ) {
			$product = wc_get_product( $id );

			if ( $product->managing_stock() ) {
				$owner            = $product->get_stock_managed_by_id();
				$demand[ $owner ] = ( $demand[ $owner ] ?? 0 ) + $units;
			}
		}

		return $demand;
	}

	/**
	 * What is in the rows of the first group, as a packer finds it.
	 *
	 * @return array<string, array{skuSource: string, effectiveSku: string, attributes: array<string, string>}> By path.
	 */
	private function identities(): array {
		$identities = array();

		foreach ( WC()->cart->get_cart() as $row ) {
			if ( ( $row['cwchoice']['group'] ?? null ) !== $this->names['A'] ) {
				continue;
			}

			$attributes = array();

			foreach ( $row['variation'] as $name => $value ) {
				$attributes[ substr( $name, strlen( 'attribute_' ) ) ] = $value;
			}

			$identities[ $row['cwchoice']['path'] ] = array(
				'skuSource'    => 0 !== $row['variation_id'] && '' === $row['data']->get_sku( 'edit' ) ? 'family' : 'own',
				'effectiveSku' => $row['data']->get_sku(),
				'attributes'   => $attributes,
			);
		}

		return $identities;
	}

	/**
	 * What a plan sells on its own, as the ordinary rows of the cart have it.
	 *
	 * @param array<int, float|int> $before Units by product before.
	 * @return list<array{string, int, int, int}>
	 */
	private function separate_rows( Plan $plan, array $before ): array {
		$rows = array();

		foreach ( WC()->cart->get_cart() as $row ) {
			$id    = $row['variation_id'] ?: $row['product_id']; // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			$added = $row['quantity'] - ( $before[ $id ] ?? 0 );

			if ( ! isset( $row['cwchoice'] ) && $added > 0 ) {
				$lines  = array_values( array_filter( $plan->lines, static fn( Line $line ): bool => $line->independent && $line->product->concrete_id() === $id ) );
				$rows[] = array( $lines[0]->path, $id, $added, intdiv( LiveCart::minor( $row['line_subtotal'] ) * $added, $row['quantity'] ) );
			}
		}

		return $rows;
	}

	/** Of the ordinary rows that no commit added. */
	private function retail_amount(): int {
		$amount = -array_sum( array_map( static fn( array $rows ): int => array_sum( array_column( $rows, 3 ) ), $this->separate ) );

		foreach ( WC()->cart->get_cart() as $row ) {
			$amount += isset( $row['cwchoice'] ) ? 0 : LiveCart::minor( $row['line_subtotal'] );
		}

		return $amount;
	}

	/**
	 * @return array<mixed>
	 */
	private function facts( string $name ): array {
		$group = LiveCart::groups()->groups()[ $this->names[ $name ] ];

		return array( LiveCart::rows()[ $group->id ], json_decode( $group->selection, true )['answers'], array_keys( $group->paths ) );
	}

	private function state(): string {
		return (string) wp_json_encode( array( WC()->cart->get_cart_for_session(), WC()->cart->get_applied_coupons(), WC()->cart->get_totals() ) );
	}
}
