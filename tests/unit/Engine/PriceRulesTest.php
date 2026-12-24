<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Change;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Amounts that no vector covers. In C01 a host of 40.00 (regular 50.00) is bought twice, with an adapter of 18.00
 * (regular 20.00) that makes the host 5 % cheaper.
 */
final class PriceRulesTest extends TestCase {
	#[DataProvider( 'offers' )]
	public function test_every_price_mode( string $price, int $amount, int $active = 1800 ): void {
		$plan = Workbench::plan( 'C01', '[{"op": "replace", "path": "/nodes/3/price", "value": ' . $price . '}]', catalog: array( 300 => array( 'active' => $active ) ) );

		$this->assertSame( array(), Workbench::codes( $plan ) );
		$this->assertSame( $amount, $plan->line( 'offer' )?->amount );
	}

	/**
	 * @return array<string, array{string, int, 2?: int}>
	 */
	public static function offers(): array {
		return array(
			'catalog'                           => array( '{"mode": "catalog"}', 1800 ),
			'included'                          => array( '{"mode": "included"}', 0 ),
			'fixed'                             => array( '{"mode": "fixed", "amount": 2100}', 2100 ),
			'fixed, but the sale is lower'      => array( '{"mode": "fixed", "amount": 2100, "saleCap": true}', 1800 ),
			'amount off'                        => array( '{"mode": "amountOff", "amount": 300}', 1500 ),
			'amount off the regular price'      => array( '{"mode": "amountOff", "basis": "regular", "amount": 300}', 1700 ),
			'more off than it costs'            => array( '{"mode": "amountOff", "amount": 1801}', 0 ),
			'percent off'                       => array( '{"mode": "percentOff", "bps": 1000}', 1620 ),
			'half a cent goes up'               => array( '{"mode": "percentPayable", "bps": 5000}', 901, 1801 ),
			'percent of the clean host price'   => array( '{"mode": "percentOfHost", "bps": 1000}', 400 ),
			'percent of the regular host price' => array( '{"mode": "percentOfHost", "basis": "regular", "bps": 1000}', 500 ),
			'a price of zero is a price'        => array( '{"mode": "catalog"}', 0, 0 ),
		);
	}

	public function test_a_line_is_rounded_once_for_all_units(): void {
		// 18.00 x 33.33 % is 5.9994 for one; three host units need 17.9982, not three times 6.00.
		$definition = '[{"op": "replace", "path": "/nodes/3/price", "value": {"mode": "percentPayable", "bps": 3333}}, {"op": "replace", "path": "/nodes/3/units", "value": {"per": "host", "min": 1, "max": 1, "step": 1, "default": 1}}]';
		$one        = Workbench::plan( 'C01', $definition, '[{"op": "replace", "path": "/quantity", "value": 1}]', array( 300 => array( 'active' => 101 ) ) );
		$three      = Workbench::plan( 'C01', $definition, '[{"op": "replace", "path": "/quantity", "value": 3}]', array( 300 => array( 'active' => 101 ) ) );

		// 0.336633 for one, 1.009899 for three.
		$this->assertSame( array( 34, 101 ), array( $one->line( 'offer' )?->amount, $three->line( 'offer' )?->amount ) );
	}

	public function test_an_empty_price_is_refused_even_for_an_included_product(): void {
		$plan = Workbench::plan(
			'C01',
			'[{"op": "replace", "path": "/nodes/3/price", "value": {"mode": "included"}}]',
			catalog: array(
				300 => array(
					'active'  => null,
					'regular' => null,
				),
			)
		);

		$this->assertSame( array( 'missing_price offer' ), Workbench::codes( $plan ) );
	}

	#[DataProvider( 'incentives' )]
	public function test_an_offer_lowers_the_host_once( string $operations, string $selection, int $host, int $deal, ?string $source ): void {
		$plan = Workbench::plan( 'C01', $operations, $selection );

		$this->assertSame( array(), Workbench::codes( $plan ) );
		$this->assertSame( array( $host, $deal ), array( $plan->line( 'host' )?->amount, $plan->line( 'host' )?->charges['hostDeal'] ?? 0 ) );
		$this->assertSame( null === $source ? array() : array( $source ), array_column( $plan->adjustments, 'source' ) );
	}

	/**
	 * @return array<string, array{string, string, int, int, string|null}>
	 */
	public static function incentives(): array {
		$second = '{"op": "add", "path": "/nodes/-", "value": {"id": "%s", "kind": "slot", "source": {"products": [{"productId": 203}]}, "select": {"min": 0, "max": 1}, "units": {"per": "group", "min": 1, "max": 1, "step": 1, "default": 1}, "price": {"mode": "catalog"}, "hostIncentive": {"percentOffBps": 1000}, "link": "linked", "fulfillment": "loose"}}';
		$chosen = '[{"op": "add", "path": "/choices/-", "value": {"path": "%s", "productId": 203, "units": 1}}]';

		return array(
			'an amount counts for each host unit' => array( '[{"op": "replace", "path": "/nodes/3/hostIncentive", "value": {"amountOff": 150}}]', '[]', 7700, -300, 'offer' ),
			'it never drops below zero'           => array( '[{"op": "replace", "path": "/nodes/3/hostIncentive", "value": {"amountOff": 4001}}]', '[]', 0, -8000, 'offer' ),
			'two units of the extra count once'   => array( '[]', '[{"op": "replace", "path": "/choices/0/units", "value": 2}]', 7600, -400, 'offer' ),
			'of two offers the first ID wins'     => array( '[' . sprintf( $second, 'extra' ) . ']', sprintf( $chosen, 'extra' ), 7200, -800, 'extra' ),
			'and never both'                      => array( '[' . sprintf( $second, 'zextra' ) . ']', sprintf( $chosen, 'zextra' ), 7600, -400, 'offer' ),
			'without the extra there is no deal'  => array( '[]', '[{"op": "replace", "path": "/choices", "value": []}]', 8000, 0, null ),
			'a detached extra grants nothing'     => array( '[{"op": "replace", "path": "/nodes/3/link", "value": "shopper"}]', '[{"op": "add", "path": "/choices/0/independent", "value": true}]', 8000, 0, null ),
			'an attached one does'                => array( '[{"op": "replace", "path": "/nodes/3/link", "value": "shopper"}]', '[]', 7600, -400, 'offer' ),
		);
	}

	public function test_a_detached_extra_costs_its_catalog_price(): void {
		$plan = Workbench::plan( 'C01', '[{"op": "replace", "path": "/nodes/3/link", "value": "shopper"}]', '[{"op": "add", "path": "/choices/0/independent", "value": true}]' );

		$this->assertSame( array( 1800, true ), array( $plan->line( 'offer' )?->amount, $plan->line( 'offer' )?->independent ) );
	}

	public function test_an_entered_amount_is_the_price(): void {
		$node = '[{"op": "add", "path": "/nodes/-", "value": {"id": "tip", "kind": "field", "type": "amount", "constraints": {"min": "1", "max": "50"}, "bindings": [{"role": "tip", "productId": 604, "units": {"per": "group", "count": 1}, "price": {"mode": "answer"}, "fulfillment": "virtual"}]}}]';
		$tip  = static fn( string $answer ): Plan => Workbench::plan( 'C01', $node, '[{"op": "add", "path": "/answers/tip", "value": "' . $answer . '"}]' );

		$this->assertSame( 1250, $tip( '12.50' )->line( 'tip' )?->amount );
		$this->assertSame( array( 'out_of_range tip' ), Workbench::codes( $tip( '50.01' ) ) );
		$this->assertSame( array( 'out_of_range tip' ), Workbench::codes( $tip( '-5' ) ) );
		$this->assertNotSame( array(), Workbench::codes( $tip( '12.505' ) ), 'A price has the decimals of the currency' );
	}

	public function test_amounts_that_cannot_be_exact_are_refused(): void {
		$huge  = array( 'active' => intdiv( Money::MAX, 2 ) + 1 );
		$codes = array();

		foreach ( array(
			100 => 101,
			300 => 300,
		) as $id ) {
			$codes[] = Workbench::codes( Workbench::plan( 'C01', '[{"op": "replace", "path": "/nodes/3/price", "value": {"mode": "catalog"}}]', '[{"op": "replace", "path": "/choices/0/units", "value": 2}]', array( $id => $huge ) ) );
		}

		// Each line fits here, their sum does not.
		$codes[] = Workbench::codes( Workbench::plan( 'C01', '[{"op": "replace", "path": "/nodes/3/price", "value": {"mode": "catalog"}}, {"op": "replace", "path": "/nodes/3/hostIncentive", "value": {"amountOff": 1}}]', '[{"op": "replace", "path": "/quantity", "value": 1}]', array( 101 => $huge, 300 => $huge ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		$this->assertSame( array( array( 'limit_exceeded host' ), array( 'limit_exceeded offer' ), array( 'limit_exceeded' ) ), $codes );
	}

	/**
	 * The offer price itself is not a sale, but a coupon that skips sale items has to skip this adapter.
	 */
	public function test_a_line_knows_the_catalog_price_and_the_sale_of_its_product(): void {
		$plan = Workbench::plan( 'C01' );

		$this->assertSame( array( 1800, true ), array( $plan->line( 'offer' )?->catalog_amount, $plan->line( 'offer' )?->on_sale ) );
		$this->assertFalse( Workbench::plan( 'C01', catalog: array( 300 => array( 'regular' => 1800 ) ) )->line( 'offer' )?->on_sale );
	}

	/**
	 * A cart that was accepted at the prices of C01, after something changed.
	 *
	 * @param array<int, array<string, mixed>> $catalog
	 */
	#[DataProvider( 'changes' )]
	public function test_what_changed_since_a_plan_was_accepted( Change $expected, array $catalog = array(), string $definition = '[]', ?PriceContext $prices = null ): void {
		$record = json_decode( (string) json_encode( Workbench::plan( 'C01' )->record() ), true );
		$plan   = Workbench::plan( 'C01', $definition, catalog: $catalog, prices: $prices );

		$this->assertSame( $expected, $plan->change_since( $record ) );
	}

	/**
	 * @return array<string, array{Change, 1?: array<int, array<string, mixed>>, 2?: string, 3?: PriceContext}>
	 */
	public static function changes(): array {
		return array(
			'nothing'                           => array( Change::None ),
			'only the wording'                  => array( Change::None, array(), '[{"op": "replace", "path": "/nodes/0/label", "value": "How long?"}]' ),
			'a lower price'                     => array( Change::Cheaper, array( 600 => array( 'active' => 899 ) ) ),
			'a higher price'                    => array( Change::Dearer, array( 600 => array( 'active' => 901 ) ) ),
			'the same total in other lines'     => array( Change::Cheaper, array( 600 => array( 'active' => 901 ), 601 => array( 'active' => 299 ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'one line up, the total up'         => array( Change::Dearer, array( 600 => array( 'active' => 902 ), 601 => array( 'active' => 299 ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'another product behind the answer' => array( Change::Blocked, array(), '[{"op": "replace", "path": "/nodes/0/options/1/bindings/0/productId", "value": 603}]' ),
			'another fulfillment'               => array( Change::Blocked, array(), '[{"op": "replace", "path": "/nodes/3/fulfillment", "value": "installed"}]' ),
			'sold out'                          => array( Change::Blocked, array( 300 => array( 'stock' => 0 ) ) ),
			'another currency'                  => array( Change::Dearer, array(), '[]', new PriceContext( 'EUR', 2 ) ),
			'another price list, same amounts'  => array( Change::Dearer, array(), '[]', new PriceContext( 'USD', 2, name: 'trade' ) ),
		);
	}

	/**
	 * A quote is only good for the very same offer.
	 */
	public function test_the_quote_fingerprint_covers_everything_that_was_offered(): void {
		$plans = array(
			Workbench::plan( 'C01' ),
			Workbench::plan( 'C01', selection: '[{"op": "replace", "path": "/quantity", "value": 1}]' ),
			Workbench::plan( 'C01', selection: '[{"op": "replace", "path": "/answers/label", "value": "bench"}]' ),
			Workbench::plan( 'C01', '[{"op": "replace", "path": "/revision", "value": 8}]', '[{"op": "replace", "path": "/definitionRevision", "value": "cable@8"}]' ),
			Workbench::plan( 'C01', catalog: array( 600 => array( 'active' => 901 ) ) ),
			Workbench::plan( 'C01', prices: new PriceContext( 'EUR', 2 ) ),
			Workbench::plan( 'C01', prices: new PriceContext( 'USD', 2, true ) ),
			Workbench::plan( 'C01', prices: new PriceContext( 'USD', 2, true, tax_exempt: true ) ),
			Workbench::plan( 'C01', prices: new PriceContext( 'USD', 2, name: 'trade' ) ),
		);

		$this->assertSame( array_fill( 0, count( $plans ), array() ), array_map( Workbench::codes( ... ), $plans ) );
		$this->assertCount( count( $plans ), array_unique( array_column( $plans, 'quote_fingerprint' ) ) );
		$this->assertSame( $plans[0]->quote_fingerprint, Workbench::plan( 'C01', prices: new PriceContext( 'USD', 2, tax_exempt: true ) )->quote_fingerprint, 'Amounts without tax mean the same for a customer who pays none' );
		$this->assertCount( 3, array_unique( array_column( $plans, 'fingerprint' ) ), 'Quantity and answers have a meaning; revision, prices and currency do not change it' );
	}

	public function test_the_quote_has_the_public_form(): void {
		$quote = json_decode( (string) json_encode( Workbench::plan( 'C01' )->quote() ), true );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $quote['quoteFingerprint'] );
		unset( $quote['quoteFingerprint'] );
		$this->assertSame(
			array(
				'revision'          => 'cable@7',
				'currency'          => 'USD',
				'decimals'          => 2,
				'valid'             => true,
				'issues'            => array(),
				'adjustments'       => array( 'hostDeal' => -400 ),
				'lines'             => array(
					array(
						'path'        => 'host',
						'productId'   => 100,
						'variationId' => 101,
						'units'       => 2,
						'amount'      => 7600,
					),
					array(
						'path'      => 'length',
						'productId' => 600,
						'units'     => 2,
						'amount'    => 1800,
					),
					array(
						'path'      => 'sleeve',
						'productId' => 601,
						'units'     => 2,
						'amount'    => 600,
					),
					array(
						'path'      => 'setup',
						'productId' => 602,
						'units'     => 1,
						'amount'    => 500,
					),
					array(
						'path'      => 'offer',
						'productId' => 300,
						'units'     => 1,
						'amount'    => 1620,
					),
				),
				'preCouponSubtotal' => 12120,
				'taxIncluded'       => false,
			),
			$quote
		);
	}

	/**
	 * Two definitions for one host: lines in resolved order, and the offer of the first definition wins.
	 */
	public function test_several_definitions_act_as_one(): void {
		$vector = Vectors::get( 'C01' );
		$cable  = $vector->definitions()['cable@7'];
		$extra  = Definition::from_json( '{"schemaVersion": 1, "id": "extra", "revision": 2, "preset": "accessories", "targets": {"include": [{"productId": 100}], "exclude": []}, "nodes": [{"id": "bonus", "kind": "slot", "source": {"products": [{"productId": 203}]}, "select": {"min": 0, "max": 1}, "units": {"per": "group", "min": 1, "max": 1, "step": 1, "default": 1}, "price": {"mode": "catalog"}, "hostIncentive": {"percentOffBps": 1000}, "link": "linked", "fulfillment": "loose"}], "rules": []}' );
		$plan   = static function ( Definition ...$definitions ) use ( $vector ): Plan {
			$input                     = Vectors::copy( $vector->inputs[0] );
			$input->definitionRevision = implode( '+', array_map( static fn( Definition $definition ): string => $definition->key(), $definitions ) );
			$input->choices[]          = (object) array(
				'path'      => 'bonus',
				'productId' => 203,
				'units'     => 1,
			);

			return Workbench::evaluate( array_values( $definitions ), Selection::from_data( $input ), Workbench::snapshot( $vector->catalog ) );
		};

		$this->assertSame( array( 'offer', 'cable@7+extra@2', 7600 ), array( $plan( $cable, $extra )->adjustments[0]->source, $plan( $cable, $extra )->revisions, $plan( $cable, $extra )->line( 'host' )?->amount ) );
		$this->assertSame( array( 'bonus', 'extra@2+cable@7', 7200 ), array( $plan( $extra, $cable )->adjustments[0]->source, $plan( $extra, $cable )->revisions, $plan( $extra, $cable )->line( 'host' )?->amount ) );
		$this->assertSame( array( 'host', 'bonus', 'length', 'sleeve', 'setup', 'offer' ), array_map( static fn( Line $line ): string => $line->path, $plan( $extra, $cable )->lines ) );
		$this->assertSame( array( 'id_collision' ), array_unique( array_map( static fn( string $code ): string => explode( ' ', $code )[0], Workbench::codes( $plan( $cable, $extra, $extra ) ) ) ) );
	}
}
