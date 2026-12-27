<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Form;
use Casoware\CustomChoices\Tests\Support\Selections;

/** The form and the routes in processes of their own: redirects, cookies, headers, and requests at the same moment. */
final class ChannelsTest extends HttpTestCase {
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		DefinitionStore::publish( 'cable@7' );
	}

	public function test_a_visitor_buys_without_javascript(): void {
		$shopper = $this->shopper();
		$review  = $this->submit( $shopper, $this->path( 100 ), Selections::cable() );

		$this->assertStringContainsString( 'no-store', $review->headers['cache-control'] );
		$form = Form::read( $review->body );
		$this->assertSame( array( '$121.20' ), $form->texts( '//*[@data-cwchoice-total]' ) );

		$answer = $shopper->post( $this->path( 100 ), $form->fields() );
		$this->assertSame( array( 302, 'http://shop.test' . $this->path( 100 ) ), array( $answer->status, $answer->headers['location'] ) );
		$this->assertStringContainsString( 'added to your cart', $shopper->get( $this->path( 100 ) )->body );
		$this->assertSame( array( 10500, 0, 0, 0, 1620 ), $this->amounts( $shopper ), 'The main product has the price of its choices' );
	}

	/** A double click sends the confirmation twice, and a browser may repeat it later. */
	public function test_a_confirmation_that_arrives_several_times_buys_once(): void {
		$shopper = $this->shopper();
		$body    = http_build_query( Form::read( $this->submit( $shopper, $this->path( 100 ), Selections::cable() )->body )->fields() );
		$answers = Shopper::parallel( array_map( fn(): array => $shopper->request( 'POST', $this->path( 100 ), $body ), range( 1, 3 ) ) );
		Shopper::parallel( array( $shopper->request( 'POST', $this->path( 100 ), $body ) ) );

		$this->assertSame( array( 302, 302, 302 ), array_map( static fn( Response $answer ): int => $answer->status, $answers ) );
		$this->assertCount( 1, $shopper->store( 'GET', 'cart' )->json()['extensions']['casoware-custom-choices']['groups'] );
	}

	/** The page of a product may be cached. The price in a review may not. */
	public function test_only_pages_with_choices_of_a_shopper_forbid_caches(): void {
		$page = $this->shopper()->get( $this->path( 100 ) );

		$this->assertStringNotContainsString( 'no-store', $page->headers['cache-control'] ?? '' );
		$this->assertStringContainsString( 'no-store', $this->shopper()->get( $this->path( 100 ) . '?cwchoice_review=none' )->headers['cache-control'] );
		$this->assertStringContainsString( '"restNonce":""', html_entity_decode( $page->body ), 'A guest needs none' );
	}

	public function test_a_quote_neither_starts_nor_changes_a_session(): void {
		$shopper = $this->shopper();
		$answer  = $this->ask( $shopper );

		$this->assertSame( array( 200, 'no-store, private' ), array( $answer->status, $answer->headers['cache-control'] ) );
		$this->assertSame( array(), $shopper->cookies() );
		$this->assertTrue( $answer->json()['valid'] );
	}

	/**
	 * A page that was open for a day sends no valid nonce, so WordPress takes the customer for a guest. WooCommerce would
	 * then delete the session of the customer, cart included.
	 */
	public function test_a_quote_without_a_nonce_keeps_the_cart_of_a_customer(): void {
		$customer = $this->shopper();
		$customer->log_in( 'customer' );
		$customer->store(
			'POST',
			'cart/add-item',
			array(
				'id'       => 300,
				'quantity' => 1,
			)
		);
		$answer = $this->ask( $customer );

		$this->assertSame( 200, $answer->status );
		$this->assertCount( 1, $customer->store( 'GET', 'cart' )->json()['items'] );
	}

	/** What is in the cart already counts for the stock of a quote. */
	public function test_a_quote_knows_the_cart_of_its_shopper(): void {
		$shopper = $this->shopper();
		$shopper->store(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'               => 'add',
					'requestId'        => 'request-first',
					'selection'        => Selections::cable( 4 ),
					'quoteFingerprint' => $this->ask( $shopper, 4 )->json()['quoteFingerprint'],
				),
			)
		);
		$this->assertCount( 5, $this->amounts( $shopper ) );
		$answer = $this->ask( $shopper, 4 );

		$this->assertSame( array( 409, 'insufficient_stock' ), array( $answer->status, $answer->json()['issues'][0]['error'] ) );
	}

	/** The page opens without options, because nobody has chosen the variation. The script then asks for its form. */
	public function test_options_of_one_variation_come_with_it_and_can_be_bought(): void {
		$target = (object) array(
			'productId'   => 800,
			'variationId' => 801,
		);
		DefinitionStore::publish(
			'lamp@1',
			array(
				'targets' => (object) array(
					'include' => array( $target ),
					'exclude' => array(),
				),
			)
		);
		$shopper = $this->shopper();
		$opened  = Form::read( $shopper->get( $this->path( 800 ) )->body )->fields();
		$this->assertArrayNotHasKey( 'definitionRevision', $opened['cwchoice'] );

		$chosen = array(
			'attribute_pa_mount' => 'desk',
			'variation_id'       => '801',
		) + array_diff_key( $opened, array_flip( array( 'add-to-cart', 'product_id' ) ) );
		$fields = Form::read( '<form class="cart">' . $shopper->post( '/?wc-ajax=cwchoice_form', $chosen )->body . '</form>' )->fields();
		$this->assertSame( 'lamp@1', $fields['cwchoice']['definitionRevision'] ?? null );

		$answer = $shopper->operate(
			array(
				'op'        => 'add',
				'requestId' => 'request-lamp',
			) + $shopper->offer( Selections::lamp() )
		);
		$this->assertSame( 200, $answer->status, $answer->body );
		$this->assertSame( 4000, array_sum( $this->amounts( $shopper ) ) );
	}

	private function submit( Shopper $shopper, string $path, string $selection ): Response {
		$fields = Form::fields_of( json_decode( $selection ) ) + Form::read( $shopper->get( $path )->body )->fields();
		$answer = $shopper->post( $path, $fields );
		$this->assertSame( 302, $answer->status );

		return $shopper->get( substr( strtok( $answer->headers['location'], '#' ), strlen( 'http://shop.test' ) ) );
	}

	/**
	 * @return list<int>
	 */
	private function amounts( Shopper $shopper ): array {
		return array_map( static fn( array $item ): int => (int) $item['totals']['line_subtotal'], $shopper->store( 'GET', 'cart' )->json()['items'] );
	}

	private function ask( Shopper $shopper, int $quantity = 2 ): Response {
		return Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . Selections::cable( $quantity ) . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0];
	}

	private function path( int $product_id ): string {
		return (string) wp_parse_url( (string) get_permalink( $product_id ), PHP_URL_PATH );
	}
}
