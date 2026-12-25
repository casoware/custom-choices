<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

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
}
