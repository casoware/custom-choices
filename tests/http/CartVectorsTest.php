<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use stdClass;

/** C16 and C21 with real requests: each in a process of its own that loads the cart from the session. */
final class CartVectorsTest extends HttpTestCase {
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		DefinitionStore::publish( 'cable@7' );
	}

	/** C16: the same submission again, after its answer and at the same moment, gives the same one group. */
	public function test_c16_a_duplicate_submission_replays_the_result(): void {
		$vector  = self::vector( 'C16' );
		$shopper = $this->shopper();
		$add     = array(
			'op'        => 'add',
			'requestId' => 'request-twice',
		) + $this->offer( $shopper, (string) wp_json_encode( $vector->input ) );

		$first   = $this->operate( $shopper, $add );
		$second  = $this->operate( $shopper, $add );
		$at_once = Shopper::parallel( array( $this->operation( $shopper, $add ), $this->operation( $shopper, $add ) ) );
		$this->assertSame( array( 200, 200, 200, 200 ), array_map( static fn( Response $answer ): int => $answer->status, array( $first, $second, ...$at_once ) ) );

		$cart = $shopper->store( 'GET', 'cart' )->json();
		$this->assertCount( $vector->expect->groups, $cart['extensions']['casoware-custom-choices']['groups'] );
		$this->assertSame( $vector->expect->rows, self::rows( $cart, $cart['extensions']['casoware-custom-choices']['groups'][0]['id'] ) );
	}

	/** C21: seven cables are in the cart already. The group of two becomes three, because its own two do not count. */
	public function test_c21_a_replaced_group_does_not_count_its_old_units(): void {
		$vector  = self::vector( 'C21' );
		$shopper = $this->shopper();
		$this->assertSame( 7, $vector->context->existingDemand->{'100'} );
		$this->add( $shopper, 'request-seven', Selections::cable( 7, array( 'sleeve' => false ), false ) );
		$this->add( $shopper, 'request-two', (string) wp_json_encode( $vector->input ) );
		$group = $shopper->store( 'GET', 'cart' )->json()['extensions']['casoware-custom-choices']['groups'][1];

		$change = array(
			'op'           => 'quantity',
			'groupId'      => $group['id'],
			'groupVersion' => $group['version'],
		);
		// One more than there are is refused, so the seven do count.
		$refused = $this->operate(
			$shopper,
			$change + array(
				'requestId' => 'request-four',
				'quantity'  => 4,
			)
		);
		$this->assertSame( array( 409, 'cwchoice_insufficient_stock' ), array( $refused->status, $refused->json()['code'] ), $refused->body );

		$done = $this->operate(
			$shopper,
			$change + array(
				'requestId' => 'request-three',
				'quantity'  => $vector->actions[1]->editQuantity,
			)
		);
		$this->assertSame( 200, $done->status, $done->body );
		$this->assertSame( $vector->expect->rows, self::rows( $done->json(), $group['id'] ) );
	}

	private static function vector( string $id ): stdClass {
		return array_column( Vectors::read( 'BUILDER-CASES.json' )->cases, null, 'id' )[ $id ];
	}

	/**
	 * @param array<mixed> $cart Of the Store API.
	 * @return list<array{string, int, int, int}> Path, product, units and minor units of the rows of a group, as the vectors have them.
	 */
	private static function rows( array $cart, string $group_id ): array {
		$rows = array();

		foreach ( $cart['items'] as $item ) {
			$mark = $item['extensions']['casoware-custom-choices'] ?? array();

			if ( ( $mark['groupId'] ?? null ) === $group_id ) {
				$rows[] = array( $mark['path'], $item['id'], $item['quantity'], (int) $item['totals']['line_subtotal'] );
			}
		}

		return $rows;
	}

	private function add( Shopper $shopper, string $request_id, string $selection ): void {
		$added = $this->operate(
			$shopper,
			array(
				'op'        => 'add',
				'requestId' => $request_id,
			) + $this->offer( $shopper, $selection )
		);
		$this->assertSame( 200, $added->status, $added->body );
	}

	/**
	 * @return array{selection: string, quoteFingerprint: string}
	 */
	private function offer( Shopper $shopper, string $selection ): array {
		$quote = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $selection . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0];

		return array(
			'selection'        => $selection,
			'quoteFingerprint' => $quote->json()['quoteFingerprint'],
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function operate( Shopper $shopper, array $data ): Response {
		return Shopper::parallel( array( $this->operation( $shopper, $data ) ) )[0];
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{Shopper, \CurlHandle}
	 */
	private function operation( Shopper $shopper, array $data ): array {
		return $shopper->store_request(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => $data,
			)
		);
	}
}
