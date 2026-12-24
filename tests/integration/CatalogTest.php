<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\Group;

/** The store holds the catalog that the vectors describe, and follows their patches. */
#[Group( 'smoke' )]
final class CatalogTest extends StoreTestCase {
	public function test_the_catalog_of_a_vector_reaches_the_store(): void {
		$this->patch_catalog( Vectors::get( 'S04' )->catalog );
		$this->patch_catalog( Vectors::get( 'S07' )->catalog );
		$this->patch_catalog( array( 801 => array( 'sku' => 'DEMO-LAMP-A' ) ) );
		wp_cache_flush();

		$service = wc_get_product( 602 );
		$this->assertFalse( $service->get_manage_stock() );
		$this->assertTrue( $service->is_in_stock() );
		$this->assertSame( '0', get_post_meta( 602, '_stock', true ) );

		$this->assertFalse( wc_get_product( 601 )->managing_stock() );
		$this->assertSame( 'DEMO-LAMP-A', wc_get_product( 801 )->get_sku() );
		$this->assertSame( '40.00', wc_format_decimal( wc_get_product( 101 )->get_price(), 2 ) );
		$this->assertTrue( wc_get_product( 101 )->is_on_sale() );
		$this->assertSame( 'component_only', get_post_meta( 601, '_cwchoice_sales_mode', true ) );
	}
}
