<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Storefront\Submission;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vectors;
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
}
