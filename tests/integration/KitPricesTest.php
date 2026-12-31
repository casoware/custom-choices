<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Storefront\Submission;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** The price that a page shows for a kit is the one that the shop charges for it. */
final class KitPricesTest extends StoreTestCase {
	/** The kit of K01 as its form opens: with both ends and without the spare. Then with ends that cost extra. */
	#[TestWith( array( 'included', '$25.00', 2500 ) )]
	#[TestWith( array( 'catalog', '$39.00', 3900 ) )]
	public function test_the_shown_price_is_the_one_that_is_charged( string $mode, string $shown, int $charged ): void {
		$nodes = json_decode( (string) wp_json_encode( Vectors::read( 'definitions.json' )->definitions->{'kit@2'}->nodes ) );

		foreach ( $nodes as $node ) {
			if ( $node->required ) {
				$node->price = (object) array( 'mode' => $mode );
			}
		}

		DefinitionStore::publish( 'kit@2', array( 'nodes' => $nodes ) );
		$form    = LiveCart::quotes()->form( 400 )->plan;
		$default = LiveCart::quotes()->quote( Submission::of_defaults( 400, $form->revisions, $form->form() )->json() );

		$this->assertSame( array( $shown, $charged ), array( html_entity_decode( wp_strip_all_tags( wc_get_product( 400 )->get_price_html() ) ), $default->plan->subtotal ) );
	}

	/**
	 * 100 units at half of $1.01 or $1.02: one unit costs $0.51 either way, but the line $50.50 or $51.00. With one of the
	 * products and without a tax on it, the text behind the price has the tax of the kit only: 10 percent of $25.00.
	 *
	 * @param array{int, int} $offered
	 */
	#[TestWith( array( array( 201, 202 ) ) )]
	#[TestWith( array( array( 202, 201 ) ) )]
	public function test_the_shown_price_follows_the_amount_and_the_tax_of_each_line( array $offered ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_price_display_suffix', '({price_including_tax})' );
		WC()->customer->set_billing_location( 'US', 'IL', '62701', 'Springfield' );
		WC()->customer->set_shipping_location( 'US', 'IL', '62701', 'Springfield' );
		$this->patch_catalog(
			array(
				201 => array( 'active' => 101 ),
				202 => array( 'active' => 102 ),
			)
		);

		foreach ( $offered as $id ) {
			$part = wc_get_product( $id );
			$part->set_tax_class( 'zero-rate' );
			$part->save();
		}

		$shown = static function ( string $key, array $products ): string {
			$node         = json_decode( (string) wp_json_encode( Vectors::read( 'definitions.json' )->definitions->{'kit@2'}->nodes[0] ) );
			$node->price  = array(
				'mode' => 'percentOff',
				'bps'  => 5000,
			);
			$node->units  = array(
				'per'     => 'host',
				'min'     => 100,
				'max'     => 100,
				'step'    => 1,
				'default' => 100,
			);
			$node->source = array(
				'products' => array_map(
					static fn( int $id ): array => array(
						'productId'   => 200,
						'variationId' => $id,
						'attributes'  => array( 'pa_end' => 201 === $id ? 'left' : 'right' ),
					),
					$products
				),
			);
			$change       = array( 'nodes' => array( $node ) );
			'kit@2' === $key ? DefinitionStore::publish( $key, $change ) : DefinitionStore::publish_next( 'kit@2', $change );
			wp_cache_flush();

			return html_entity_decode( wp_strip_all_tags( wc_get_product( 400 )->get_price_html() ) );
		};

		$this->assertStringContainsString( '$75.50 – $76.00', $shown( 'kit@2', $offered ) );
		$this->assertSame( '$76.00 ($78.50)', $shown( 'kit@3', array( 202 ) ) );
	}

	/** A required length that costs half of the variation: from the cheapest without it to the dearest with it. */
	public function test_a_variable_product_shows_the_cheapest_and_the_dearest_that_is_charged(): void {
		$options = array(
			array(
				'id'      => 'standard',
				'label'   => 'Standard',
				'outcome' => 'base',
			),
			array(
				'id'       => 'long',
				'label'    => 'Long',
				'outcome'  => 'bindings',
				'bindings' => array(
					array(
						'role'        => 'length',
						'productId'   => 600,
						'units'       => array(
							'per'   => 'host',
							'count' => 1,
						),
						'price'       => array(
							'mode' => 'percentOfHost',
							'bps'  => 5000,
						),
						'fulfillment' => 'virtual',
					),
				),
			),
		);
		DefinitionStore::publish(
			'cable@7',
			array(
				'nodes' => array(
					array(
						'id'       => 'length',
						'kind'     => 'field',
						'type'     => 'select',
						'label'    => 'Length',
						'required' => true,
						'options'  => $options,
					),
				),
			)
		);

		$quotes  = LiveCart::quotes();
		$charged = static fn( int $variation_id, string $length ): int => $quotes->quote(
			Selection::of( 100, $variation_id, wc_get_product( $variation_id )->get_attributes(), 1, 'cable@7', array( 'length' => $length ), array(), array() )->canonical_json()
		)->plan->subtotal;

		$this->assertSame( array( 4000, 6750 ), array( $charged( 101, 'standard' ), $charged( 102, 'long' ) ) );
		$this->assertStringContainsString( '$40.00 – $67.50', html_entity_decode( wp_strip_all_tags( wc_get_product( 100 )->get_price_html() ) ) );
	}

	/**
	 * Questions that an answer opens, takes away or limits: every allowed way to answer all of them is bought, and the
	 * range runs from the cheapest to the dearest. What nobody has to choose, here a card, is in no range.
	 *
	 * @param list<array{0: array<string, mixed>, 1: string, 2: string, 3?: string}> $rules     Condition, effect, question
	 *                                                                                         and option.
	 * @param bool                                                                   $is_known  Whether the page says a price.
	 */
	#[DataProvider( 'dependent_questions' )]
	public function test_the_range_has_every_price_that_can_be_paid( array $rules, bool $is_known = true ): void {
		$questions = array(
			'shade'  => array(
				'none'  => null,
				'plain' => 500,
				'lined' => 1200,
			),
			'color'  => array(
				'white' => 0,
				'red'   => 300,
			),
			'size'   => array(
				'small' => 400,
				'large' => 700,
			),
			'finish' => array(
				'matte' => 50,
				'gloss' => 900,
			),
			'card'   => array(
				'none' => null,
				'gift' => 5000,
			),
		);
		$answers   = array( array() );
		$nodes     = array();

		foreach ( $questions as $id => $options ) {
			$nodes[] = array(
				'id'       => $id,
				'kind'     => 'field',
				'type'     => 'radio',
				'label'    => ucfirst( $id ),
				'required' => 'card' !== $id,
				'options'  => array_map( static fn( string $option, ?int $amount ): array => self::option( $id, $option, $amount ), array_keys( $options ), $options ),
			);
			$answers = array_merge( ...array_map( static fn( ?string $option ): array => array_map( static fn( array $others ): array => $others + ( null === $option ? array() : array( $id => $option ) ), $answers ), 'card' === $id ? array( null ) : array( null, ...array_keys( $options ) ) ) );
		}

		DefinitionStore::publish(
			'mat@1',
			array(
				'nodes' => $nodes,
				'rules' => array_map(
					static fn( array $rule, int $at ): array => array(
						'id'     => "r$at",
						'when'   => $rule[0],
						'then'   => array( array( $rule[1] => array( 'field' => $rule[2] ) + ( isset( $rule[3] ) ? array( 'option' => $rule[3] ) : array() ) ) ),
						'reason' => 'Not with this shade.',
					),
					$rules,
					array_keys( $rules )
				),
			)
		);
		$quotes = LiveCart::quotes();
		$paid   = array();

		foreach ( $answers as $given ) {
			$plan = $quotes->quote( Selection::of( 850, null, array(), 1, 'mat@1', $given, array(), array() )->canonical_json() )->plan;

			if ( $plan->is_valid() ) {
				$paid[] = $plan->subtotal;
			}
		}

		$range = $quotes->price_ranges( array( array( 850, null ) ) )[0];

		$this->assertGreaterThan( 1, count( array_unique( $paid ) ) );
		$this->assertSame( $is_known ? array( min( $paid ), max( $paid ) ) : array( null, null ), array( $range->from, $range->to ) );
	}

	/**
	 * @return iterable<string, array{0: list<array{0: array<string, mixed>, 1: string, 2: string, 3?: string}>, 1?: bool}>
	 */
	public static function dependent_questions(): iterable {
		$is        = static fn( string $field, string $option ): array => array( 'eq' => array( array( 'field' => $field ), $option ) );
		$is_not    = static fn( string $field, string $option ): array => array( 'ne' => array( array( 'field' => $field ), $option ) );
		$is_one_of = static fn( string $field, string ...$options ): array => array( 'in' => array( array( 'field' => $field ), $options ) );
		$only_with = static fn( string $field, string $option ): array => array( 'any' => array( array( 'isUnset' => array( 'field' => $field ) ), array( 'ne' => array( array( 'field' => $field ), $option ) ) ) );

		yield 'three questions after one answer' => array(
			array(
				array( $only_with( 'shade', 'plain' ), 'hide', 'color' ),
				array( $only_with( 'shade', 'plain' ), 'hide', 'size' ),
				array( $only_with( 'shade', 'plain' ), 'hide', 'finish' ),
			),
		);
		yield 'questions after different answers' => array(
			array(
				array( $only_with( 'shade', 'plain' ), 'hide', 'finish' ),
				array( $only_with( 'shade', 'lined' ), 'hide', 'size' ),
				array( $is( 'shade', 'none' ), 'hide', 'color' ),
			),
		);
		yield 'an answer without the others' => array( array( array( $is_not( 'shade', 'none' ), 'hide', 'finish' ), array( $is_one_of( 'shade', 'none', 'lined' ), 'hide', 'size' ) ) );
		yield 'a question after one that is asked after another one' => array(
			array(
				array( $only_with( 'shade', 'plain' ), 'hide', 'color' ),
				array( $only_with( 'color', 'white' ), 'hide', 'finish' ),
			),
		);
		yield 'options that another answer rules out' => array(
			array(
				array( $is_not( 'shade', 'none' ), 'disable', 'finish', 'gloss' ),
				array( $is_one_of( 'shade', 'plain', 'lined' ), 'hide', 'size', 'large' ),
				array( $is( 'color', 'red' ), 'disable', 'shade', 'none' ),
			),
		);
		yield 'a number of units' => array(
			array(
				array(
					array( 'gt' => array( array( 'host' => 'quantity' ), 5 ) ),
					'hide',
					'size',
				),
			),
			false,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function option( string $question, string $id, ?int $amount ): array {
		return array(
			'id'    => $id,
			'label' => ucfirst( $id ),
		) + ( null === $amount ? array( 'outcome' => 'base' ) : array(
			'outcome'  => 'bindings',
			'bindings' => array(
				array(
					'role'        => $question,
					'productId'   => 820,
					'units'       => array(
						'per'   => 'host',
						'count' => 1,
					),
					'price'       => array(
						'mode'   => 'fixed',
						'amount' => $amount,
					),
					'fulfillment' => 'virtual',
				),
			),
		) );
	}
}
