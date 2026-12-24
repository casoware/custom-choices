<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Plan\Change;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What ties an accessory to its host, and how many of it can be chosen. All cases start from C01. */
final class OfferRulesTest extends TestCase {
	private const SHOPPER = '[{"op": "replace", "path": "/nodes/3/link", "value": "shopper"}]';

	private const OWN = '[{"op": "add", "path": "/choices/0/independent", "value": true}]';

	/** SPEC 2.1, "Link modes": without a word from the shopper, an accessory belongs to the host. */
	#[DataProvider( 'links' )]
	public function test_who_decides_about_the_link( string $link, ?bool $asked, ?bool $independent, string $refusal = '' ): void {
		$plan = Workbench::plan(
			'C01',
			'[{"op": "replace", "path": "/nodes/3/link", "value": "' . $link . '"}]',
			null === $asked ? '[]' : '[{"op": "add", "path": "/choices/0/independent", "value": ' . ( $asked ? 'true' : 'false' ) . '}]'
		);

		$this->assertSame( '' === $refusal ? array() : array( $refusal ), Workbench::codes( $plan ) );
		$this->assertSame( $independent, $plan->line( 'offer' )?->independent );

		if ( null !== $independent ) {
			$this->assertSame( $independent ? array( 8000, 1800 ) : array( 7600, 1620 ), array( $plan->line( 'host' )?->amount, $plan->line( 'offer' )?->amount ) );
		}
	}

	/**
	 * @return array<string, array{string, bool|null, bool|null, 3?: string}>
	 */
	public static function links(): array {
		return array(
			'linked'                            => array( 'linked', null, false ),
			'linked, as asked'                  => array( 'linked', false, false ),
			'linked, asked for apart'           => array( 'linked', true, null, 'linked_item offer' ),
			'independent'                       => array( 'independent', null, true ),
			'independent, whatever is asked'    => array( 'independent', false, true ),
			'up to a shopper who says nothing'  => array( 'shopper', null, false ),
			'up to a shopper who wants a group' => array( 'shopper', false, false ),
			'up to a shopper who wants both'    => array( 'shopper', true, true ),
		);
	}

	public function test_only_a_product_that_can_be_bought_alone_leaves_the_group(): void {
		$component = Workbench::plan( 'C01', self::SHOPPER, self::OWN, array( 300 => array( 'salesMode' => 'component_only' ) ) );
		$this->assertSame( array( 'component_only_detach offer' ), Workbench::codes( $component ) );
	}

	/** A part of an answer has a path as well. It is no accessory. */
	#[DataProvider( 'detached_parts' )]
	public function test_a_part_of_an_answer_never_leaves_the_group( string $path, int $product_id, string $refusal ): void {
		$choice = '{"path": "' . $path . '", "productId": ' . $product_id . ', "units": 2, "independent": true}';
		$plan   = Workbench::plan( 'C01', '[]', '[{"op": "add", "path": "/choices/1", "value": ' . $choice . '}]' );

		$this->assertSame( array( $refusal ), Workbench::codes( $plan ) );
		$this->assertSame( array(), $plan->lines );
	}

	/**
	 * @return array<string, array{string, int, string}>
	 */
	public static function detached_parts(): array {
		return array(
			'a component'                => array( 'sleeve', 601, 'component_only_detach sleeve' ),
			'a service'                  => array( 'setup', 602, 'component_only_detach setup' ),
			'a product that sells alone' => array( 'sleeve', 300, 'linked_item sleeve' ),
			'a product nobody knows'     => array( 'sleeve', 999, 'linked_item sleeve' ),
			'the host'                   => array( 'host', 101, 'unknown_node choices/1/path' ),
			'no part at all'             => array( 'other', 601, 'unknown_node choices/1/path' ),
		);
	}

	/** The shop sells the ordinary row, so the cart has nothing to compare there. */
	public function test_the_price_of_an_ordinary_row_is_no_change_of_the_group(): void {
		$bought = Workbench::plan( 'C01', self::SHOPPER, self::OWN )->record();
		$this->assertSame( array( 'host', 'length', 'sleeve', 'setup' ), array_keys( $bought['amounts'] ) );

		$dearer = Workbench::plan( 'C01', self::SHOPPER, self::OWN, array( 300 => array( 'active' => 1900 ) ) );
		$this->assertSame( Change::None, $dearer->change_since( $bought ) );

		// It does not make up for a higher price of the host either.
		$mixed = Workbench::plan(
			'C01',
			self::SHOPPER,
			self::OWN,
			array(
				101 => array( 'active' => 4100 ),
				300 => array( 'active' => 100 ),
			)
		);
		$this->assertSame( Change::Dearer, $mixed->change_since( $bought ) );
	}

	/** A price list of a customer replaces the active price. The shop charges an ordinary row without it. */
	public function test_an_ordinary_row_has_the_price_of_the_shop(): void {
		$named = array(
			300 => array(
				'active_price' => 1000,
				'shop_price'   => 1800,
			),
		);

		$linked = Workbench::plan( 'C01', self::SHOPPER, products: $named )->line( 'offer' );
		$own    = Workbench::plan( 'C01', self::SHOPPER, self::OWN, products: $named )->line( 'offer' );
		$this->assertSame( array( 900, 1000 ), array( $linked?->amount, $linked?->catalog_amount ) );
		$this->assertSame( array( 1800, 1800 ), array( $own?->amount, $own?->catalog_amount ) );
	}

	/** Per group, the number stays what it is when more hosts are bought. Per host, each of them gets its share. */
	#[DataProvider( 'units' )]
	public function test_units_and_their_limits( string $units, int $hosts, int $chosen, int|string $result ): void {
		$plan = Workbench::plan(
			'C01',
			'[{"op": "replace", "path": "/nodes/3/units", "value": ' . $units . '}]',
			'[{"op": "replace", "path": "/quantity", "value": ' . $hosts . '}, {"op": "replace", "path": "/choices/0/units", "value": ' . $chosen . '}]'
		);

		$this->assertSame( is_int( $result ) ? array() : array( $result ), Workbench::codes( $plan ) );
		$this->assertSame( is_int( $result ) ? $result : null, $plan->line( 'offer' )?->units );
	}

	/**
	 * @return array<string, array{string, int, int, int|string}>
	 */
	public static function units(): array {
		$fixed = '{"per": "group", "min": 1, "max": 1, "step": 1, "default": 1}';
		$group = '{"per": "group", "min": 2, "max": 6, "step": 2, "default": 2}';
		$host  = '{"per": "host", "min": 1, "max": 2, "step": 1, "default": 1}';

		return array(
			'fixed for the group'          => array( $fixed, 3, 1, 1 ),
			'fixed, but two are asked for' => array( $fixed, 3, 2, 'quantity_range offer' ),
			'editable for the group'       => array( $group, 3, 6, 6 ),
			'more than the group may have' => array( $group, 3, 8, 'quantity_range offer' ),
			'between two steps'            => array( $group, 3, 3, 'quantity_range offer' ),
			'for each host'                => array( $host, 3, 2, 6 ),
			'more than each host may have' => array( $host, 3, 3, 'quantity_range offer' ),
			'the total does not count'     => array( $host, 1, 2, 2 ),
		);
	}
}
