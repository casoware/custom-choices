<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Cart\Outcome;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * Vectors with a real cart: every amount is read from what WooCommerce charges. Which vectors run is in the manifest.
 */
final class GroupCartVectorsTest extends StoreTestCase {
	private Vector $vector;

	/** @var list<string> */
	private array $selections;

	/** @var array<string, StoredDefinition> By ID of the document. */
	private array $stored = array();

	/** @var array<string, string> Group ID by the name in the vector. */
	private array $names = array();

	/** @var array<string, array<mixed>> Rows and answers of a group right after its commit. */
	private array $committed = array();

	private ?Offer $quote     = null;
	private ?Outcome $outcome = null;

	/** Rows, retail rows, coupons and totals before the last step. */
	private string $before = '';

	/** @var array<string, int> Counts taken during the steps. */
	private array $counts = array();

	#[DataProvider( 'vectors' )]
	public function test_a_vector_in_the_cart_of_the_store( Vector $vector ): void {
		$this->vector     = $vector;
		$this->selections = array_map( Json::canonical( ... ), $vector->inputs );
		$this->patch_catalog( $vector->catalog );

		foreach ( $this->documents() as $key ) {
			$this->stored[ strtok( $key, '@' ) ] = DefinitionStore::publish( $key );
		}

		foreach ( $vector->context['existingDemand'] ?? array() as $id => $units ) {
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

			if ( null !== $this->outcome?->rejection ) {
				break;
			}
		}

		$error = array_intersect_key( $vector->expect, array_flip( array( 'error', 'path', 'owner', 'httpStatus' ) ) );

		if ( array() === $error ) {
			$this->assertNull( $this->outcome?->rejection?->details() );
		} else {
			$actual = array_intersect_key( ( $this->outcome?->rejection?->details()[0] ?? array() ) + array( 'httpStatus' => $this->outcome?->rejection?->http_status() ), $error );
			ksort( $error );
			ksort( $actual );
			$this->assertSame( $error, $actual );
			$this->assertSame( $this->before, $this->state(), 'A refused step leaves the cart as it was' );

			$this->next_request();
			$this->assertSame( $this->before, $this->state(), 'Nothing of it was stored either' );
		}

		foreach ( array_diff_key( $vector->expect, $error ) as $key => $expected ) {
			$this->assert_result( $key, $expected );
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
				$this->quote = LiveCart::quotes()->quote( $this->selections[0] );
				$this->assertTrue( $this->quote->is_valid() );
				break;
			case 'commitOldQuote':
				$this->outcome = LiveCart::groups()->add( 'request-of-A', $this->selections[0], (string) $this->quote?->plan?->quote_fingerprint );
				break;
			case 'recalculate':
				WC()->cart->calculate_totals();
				$this->assertSame( $this->before, $this->state() );
				break;
			case 'restore':
				$this->next_request();
				break;
			case 'checkout':
				$this->next_request();
				do_action( 'woocommerce_check_cart_items' );
				$this->assertSame( array(), wc_get_notices() );

				foreach ( LiveCart::groups()->groups() as $group ) {
					$this->assertSame( GroupState::Ok, $group->state() );
				}

				WC()->cart->calculate_totals();
				$this->next_request();
				break;
			case 'remove':
				$this->assertSame( 'host', $argument );
				WC()->cart->remove_cart_item( LiveCart::key( $this->names['A'], 'host' ) );
				$this->counts['remainingGroupRows']     = count( array_merge( ...array_values( LiveCart::rows() ) ) );
				$this->counts['remainingComponentRows'] = count( WC()->cart->get_cart() );
				$this->next_request();
				break;
			case 'undo':
				$this->outcome                = LiveCart::groups()->undo( 'request-undo', $this->names['A'] );
				$this->counts['restoredRows'] = count( LiveCart::rows()[ $this->names['A'] ] );
				$this->assertSame( $this->committed['A'], $this->facts( 'A' ) );
				break;
			default:
				$this->fail( "No action $action" );
		}
	}

	private function commit( string $name ): void {
		$selection     = $this->selections[ 'B' === $name ? 1 : 0 ] ?? $this->selections[0];
		$this->outcome = LiveCart::groups()->add( "request-of-$name", $selection, LiveCart::fingerprint( $selection ) );

		if ( null !== $this->outcome->group ) {
			$this->assertSame( isset( $this->names[ $name ] ), $this->outcome->is_replay );
			$this->names[ $name ]     = $this->outcome->group->id;
			$this->committed[ $name ] = $this->facts( $name );
			$this->assertStringContainsString( '"definitionRevision":"' . $this->vector->inputs[0]->definitionRevision . '"', $this->outcome->group->selection );
		}
	}

	private function change( stdClass $action ): void {
		foreach ( get_object_vars( $action ) as $name => $value ) {
			$group = LiveCart::groups()->groups()[ $this->names[ explode( ':', $name )[1] ?? 'A' ] ?? '' ] ?? null;

			switch ( explode( ':', $name )[0] ) {
				case 'changeActive':
					$this->patch_catalog( array_map( static fn( int $active ): array => array( 'active' => $active ), get_object_vars( $value ) ) );
					break;
				case 'publishRevision':
					$published = $this->vector->published( $value );
					$stored    = $this->stored[ $published->id ];
					$draft     = DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, $published->canonical_json() );
					DefinitionStore::open()->publish( $stored->key, $draft->lock_version, $published->revision - 1 );
					break;
				case 'editQuantity':
					$this->outcome = LiveCart::groups()->quantity( 'request-quantity', $group->id, $group->version, $value );
					break;
				case 'edit':
					$selection = json_decode( $group->selection );

					foreach ( get_object_vars( $value ) as $node => $answer ) {
						$selection->answers->{$node} = $answer;
					}

					$selection     = Json::canonical( $selection );
					$this->outcome = LiveCart::groups()->replace( 'request-edit', $group->id, $group->version, $selection, LiveCart::fingerprint( $selection, $group->id ) );
					$this->assertSame( array( $group->id, $group->version + 1 ), array( $this->outcome->group?->id, $this->outcome->group?->version ) );
					break;
				default:
					$this->fail( "No action $name" );
			}
		}
	}

	private function assert_result( string $key, mixed $expected ): void {
		$rows   = array_filter( array_map( static fn( string $id ): array => LiveCart::rows()[ $id ] ?? array(), $this->names ) );
		$groups = LiveCart::groups()->groups();
		$first  = $groups[ $this->names['A'] ?? '' ] ?? null;
		$actual = match ( $key ) {
			'unchanged'         => $this->before === $this->state(),
			'newSubtotal'       => $this->outcome?->rejection?->offer?->plan?->subtotal,
			'groups'            => count( $groups ),
			'preCouponSubtotal' => LiveCart::minor( WC()->cart->get_subtotal() ) - $this->retail_amount(),
			'groupSubtotals'    => array_map( static fn( array $group ): int => array_sum( array_column( $group, 3 ) ), $rows ),
			'cartDemand'        => $this->demand( array_merge( ...array_values( $rows ) ) ),
			'demand'            => $this->demand( array_merge( ...array_values( $rows ) ) ),
			'lines',
			'linesPerGroup'     => array_column( $rows['A'], 3, 0 ),
			'rows'              => array_values( array_unique( array_values( $rows ), SORT_REGULAR ) ),
			'answers'           => (array) json_decode( (string) $first?->selection, true )['answers'],
			'definitionRevision' => json_decode( (string) $first?->selection )->definitionRevision,
			'unchangedGroups'   => array_keys( array_filter( $this->committed, fn( array $facts, string $name ): bool => $facts === $this->facts( $name ), ARRAY_FILTER_USE_BOTH ) ),
			'remainingGroupRows',
			'remainingComponentRows',
			'restoredRows'      => $this->counts[ $key ],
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

	private function retail_amount(): int {
		$amount = 0;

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
