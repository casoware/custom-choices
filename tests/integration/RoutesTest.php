<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use WP_REST_Response;

/** `POST quote` and `GET products/{id}/form`. */
final class RoutesTest extends StoreTestCase {
	private const NAMESPACE = '/casoware-custom-choices/v1';

	/** What only the server may know, in whatever depth of an answer. */
	private const PRIVATE = array( 'demand', 'trace', 'allocations', 'packages', 'contentHashes', 'compositeHash', 'pricingHash', 'unitCosts' );

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
	}

	public function test_a_quote_says_what_a_selection_costs(): void {
		$response = $this->quote( json_decode( Selections::cable() ), array( 'sequence' => 7 ) );
		$quote    = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] );
		$this->assertSame( array( 7, true, 12120, 'USD', array() ), array( $quote['sequence'], $quote['valid'], $quote['preCouponSubtotal'], $quote['currency'], $quote['issues'] ) );
		$this->assertSame( array( '$76.00', '$18.00', '$6.00', '$5.00', '$16.20' ), array_column( $quote['summary']['lines'], 'price' ) );
		$this->assertSame( '$121.20', $quote['summary']['total'] );
		$this->assertSame( LiveCart::fingerprint( Selections::cable() ), $quote['quoteFingerprint'] );
		$this->assert_public( $quote );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	/** The form goes on working: it gets the issue and the controls. */
	public function test_an_invalid_selection_is_answered_with_its_issues_and_controls(): void {
		$selection = json_decode( Selections::cable() );
		unset( $selection->answers->length );
		$response = $this->quote( $selection );
		$quote    = $response->get_data();

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( array( 'cwchoice_required', 422, false, 'required', 'length' ), array( $quote['code'], $quote['data']['status'], $quote['valid'], $quote['issues'][0]['error'], $quote['issues'][0]['path'] ) );
		$this->assertNotSame( '', $quote['issues'][0]['message'] );
		$this->assertContains( 'length', array_column( $quote['controls'], 'path' ) );
		$this->assertNull( $quote['summary'] );
		$this->assert_public( $quote );
	}

	/**
	 * @param array<string, mixed> $selection Added to a valid one.
	 * @param array<string, mixed> $body      Added to the body.
	 */
	#[DataProvider( 'prices_of_a_client' )]
	public function test_a_price_of_the_client_is_refused( array $selection, array $body, string $path ): void {
		$response = $this->quote( (object) array_replace( (array) json_decode( Selections::cable() ), $selection ), $body );

		$this->assertSame( array( 400, 'unexpected_property', $path ), array( $response->get_status(), $response->get_data()['issues'][0]['error'], $response->get_data()['issues'][0]['path'] ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
	 */
	public static function prices_of_a_client(): array {
		return array(
			'in the selection' => array( array( 'unitPrice' => 20 ), array(), 'unitPrice' ),
			'next to it'       => array( array(), array( 'subtotal' => 20 ), 'subtotal' ),
		);
	}

	/** WordPress turns `{}` into a list. The route has to see the difference. */
	public function test_an_empty_list_is_no_empty_object(): void {
		$selection          = json_decode( Selections::cable() );
		$selection->answers = new stdClass();
		$this->assertSame( 'required', $this->quote( $selection )->get_data()['issues'][0]['error'] );

		$selection->answers = array();
		$this->assertSame( 'malformed_input', $this->quote( $selection )->get_data()['issues'][0]['error'] );
	}

	/** The units of the group that is edited are free for the edit. */
	public function test_a_quote_for_an_edit_leaves_out_what_the_group_holds(): void {
		$group     = LiveCart::add( Selections::cable( 5 ) );
		$selection = json_decode( Selections::cable( 5 ) );

		$this->assertSame( 'insufficient_stock', $this->quote( $selection )->get_data()['issues'][0]['error'] );
		$this->assertTrue( $this->quote( $selection, array( 'groupId' => $group->id ) )->get_data()['valid'] );
	}

	public function test_quotes_and_forms_are_limited_per_minute(): void {
		$this->fix_clock( '2026-01-01 12:00:10' );
		do_action( 'woocommerce_set_cart_cookies', true );
		$selection = json_decode( Selections::cable() );

		for ( $count = 1; $count <= 60; $count++ ) {
			$this->assertSame( 200, $this->quote( $selection )->get_status() );
		}

		$response = $this->quote( $selection );
		$this->assertSame( array( 429, '60', 'cwchoice_rate_limited' ), array( $response->get_status(), $response->get_headers()['Retry-After'], $response->get_data()['code'] ) );
		$this->assertSame( 200, $this->rest( 'GET', self::NAMESPACE . '/products/100/form' )->get_status(), 'Controls count on their own' );

		$this->fix_clock( '2026-01-01 12:01:10' );
		$this->assertSame( 200, $this->quote( $selection )->get_status() );
	}

	/** Without a session only the address of the connection counts, whatever the headers say. */
	public function test_a_visitor_without_a_session_is_counted_by_address(): void {
		$this->fix_clock( '2026-01-01 12:00:10' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

		for ( $count = 1; $count <= 600; $count++ ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = "198.51.100.$count";
			$response                        = $this->rest( 'GET', self::NAMESPACE . '/products/999999/form' );
			$this->assertSame( 404, $response->get_status() );
		}

		$this->assertSame( 429, $this->rest( 'GET', self::NAMESPACE . '/products/999999/form' )->get_status() );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
		$this->assertSame( 404, $this->rest( 'GET', self::NAMESPACE . '/products/999999/form' )->get_status() );
	}

	public function test_the_form_of_a_product_lists_its_controls(): void {
		$response = $this->rest( 'GET', self::NAMESPACE . '/products/100/form?variation=101' );
		$form     = $response->get_data();

		$this->assertSame( array( 200, 'no-store, private' ), array( $response->get_status(), $response->get_headers()['Cache-Control'] ) );
		$this->assertSame( array( 'cable@7', 'USD', 2, false ), array( $form['revision'], $form['currency'], $form['decimals'], $form['taxIncluded'] ) );
		$this->assertSame( array( 'length', 'sleeve', 'label', 'offer' ), array_column( $form['controls'], 'path' ) );
		$this->assert_public( $form );
	}

	public function test_labels_come_in_the_language_that_is_asked_for(): void {
		$stored   = DefinitionStore::open()->with_status( DefinitionStatus::Published )[0];
		$document = json_decode( DefinitionStore::fixture( 'cable@7' ) );

		$document->revision     = 8;
		$document->translations = array( 'de_DE' => array( 'length.label' => 'Länge' ) );
		$draft                  = DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, (string) wp_json_encode( $document ) );
		DefinitionStore::open()->publish( $stored->key, $draft->lock_version, 7 );

		$this->assertSame( 'Länge', $this->rest( 'GET', self::NAMESPACE . '/products/100/form?locale=de_DE' )->get_data()['controls'][0]['label'] );
		$this->assertNotSame( 'Länge', $this->rest( 'GET', self::NAMESPACE . '/products/100/form' )->get_data()['controls'][0]['label'] );
		$this->assertSame( 400, $this->rest( 'GET', self::NAMESPACE . '/products/100/form?locale=../x' )->get_status() );
	}

	/**
	 * What has no page has no form either.
	 *
	 * @param array{post_status?: string, post_password?: string} $changes Of the post.
	 */
	#[DataProvider( 'hidden_products' )]
	public function test_a_product_that_shoppers_cannot_see_has_no_form( int $product_id, array $changes ): void {
		if ( array() !== $changes ) {
			wp_update_post( array( 'ID' => $product_id ) + $changes );
			wp_cache_flush();
		}

		$response = $this->rest( 'GET', self::NAMESPACE . "/products/$product_id/form" );
		$this->assertSame( array( 404, 'cwchoice_product_unavailable' ), array( $response->get_status(), $response->get_data()['code'] ) );
	}

	/**
	 * @return array<string, array{int, array{post_status?: string, post_password?: string}}>
	 */
	public static function hidden_products(): array {
		return array(
			'missing'           => array( 999999, array() ),
			'a draft'           => array( 100, array( 'post_status' => 'draft' ) ),
			'behind a password' => array( 100, array( 'post_password' => 'secret' ) ),
			'only a component'  => array( 602, array() ),
		);
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function quote( stdClass $selection, array $body = array() ): WP_REST_Response {
		return $this->rest( 'POST', self::NAMESPACE . '/quote', array( 'selection' => $selection ) + $body );
	}

	/**
	 * @param array<string, mixed> $answer
	 */
	private function assert_public( array $answer ): void {
		$keys = array();
		$walk = static function ( array $level ) use ( &$walk, &$keys ): void {
			foreach ( $level as $key => $value ) {
				$keys[ $key ] = true;

				if ( is_array( $value ) ) {
					$walk( $value );
				}
			}
		};
		$walk( json_decode( (string) wp_json_encode( $answer ), true ) );

		$this->assertSame( array(), array_intersect( self::PRIVATE, array_keys( $keys ) ) );
	}
}
