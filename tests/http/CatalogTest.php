<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** A store has many processes, and each one remembers what it has read. */
final class CatalogTest extends HttpTestCase {
	public function test_a_change_of_another_process_is_in_the_next_snapshot(): void {
		$this->assertSame( array( 1800, 8, 'ADAPTER' ), self::facts() );
		$this->assertTrue( Worker::run( 'change_product', array( 300, '12.34', 5, 'ADAPTER-2' ) ) );

		// Neither the cache of this process nor the instance that WooCommerce shares is cleared here.
		$this->assertSame( array( 1234, 5, 'ADAPTER-2' ), self::facts() );
	}

	/** A statement that goes past WordPress leaves the persistent cache as it was, too. */
	public function test_a_change_in_the_database_alone_is_in_the_next_snapshot(): void {
		$this->assertNotSame( 1700, self::facts()[0] );
		$GLOBALS['wpdb']->update(
			$GLOBALS['wpdb']->postmeta,
			array( 'meta_value' => '17.00' ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Test data.
			array(
				'post_id'  => 300,
				'meta_key' => '_price', // phpcs:ignore WordPress.DB.SlowDBQuery -- Test data.
			)
		);
		$this->assertSame( 1700, self::facts()[0] );
	}

	/**
	 * @return array{int|null, int, string} Price, stock and SKU of the adapter.
	 */
	private static function facts(): array {
		wc_get_product( 300 );
		$catalog = ( new SnapshotBuilder( DefinitionStore::database() ) )->build( array( 300 ) )->catalog;

		return array( $catalog->products[300]->active_price, $catalog->pools[300]->quantity, $catalog->products[300]->own_sku );
	}
}
