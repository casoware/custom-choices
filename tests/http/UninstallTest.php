<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Import\Records;
use Casoware\CustomChoices\Import\WorkingImport;
use Casoware\CustomChoices\Storage\CheckRecords;
use Casoware\CustomChoices\Storage\Schema;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\Group;

/** Deleting the plugin, in a store of its own for each case. */
final class UninstallTest extends HttpTestCase {
	private const ROLES = array( 'administrator', 'shop_manager' );

	protected function setUp(): void {
		self::setUpBeforeClass();
	}

	public function test_nothing_is_deleted_by_default(): void {
		foreach ( array( null, array( 'delete_on_uninstall' => false ), array( 'delete_on_uninstall' => 'no' ) ) as $settings ) {
			self::setUpBeforeClass();

			if ( null !== $settings ) {
				Worker::run( 'set_settings', array( $settings ) );
			}

			$this->assertSame(
				array(
					'cleanup'      => false,
					'tables'       => Schema::TABLES,
					'version'      => '7',
					'settings'     => $settings ?? false,
					'capabilities' => self::ROLES,
				),
				Worker::run( 'uninstall' )
			);
		}
	}

	public function test_the_setting_deletes_the_configuration_but_no_order_or_product_data(): void {
		$order = wc_create_order();
		$order->add_product( wc_get_product( 300 ) );
		$order->update_meta_data( '_cwchoice_snapshot_1', 'kept' );
		$order->save();
		update_post_meta( 300, '_cwchoice_sales_mode', 'both' );
		add_post_meta( 300, '_cwchoice_form_of', 100 );
		update_option( 'cwchoice_broken_definitions', array( 'cable' ), false );
		update_option( 'cwchoice_owned_products', array( 100 ), false );
		( new CheckRecords( DefinitionStore::database() ) )->save( 'interrupted', array() );
		get_role( 'editor' )?->add_cap( 'cwchoice_fulfill' );
		Worker::run( 'create_definition', array( 'cable@7' ) );
		Worker::run( 'set_settings', array( array( 'delete_on_uninstall' => true ) ) );

		$this->assertSame(
			array(
				'cleanup'      => false,
				'tables'       => array(),
				'version'      => false,
				'settings'     => false,
				'capabilities' => array(),
			),
			Worker::run( 'uninstall' )
		);

		wp_cache_flush();
		$this->assertSame( 'kept', wc_get_order( $order->get_id() )->get_meta( '_cwchoice_snapshot_1' ) );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_items() );
		$this->assertSame( 'both', get_post_meta( 300, '_cwchoice_sales_mode', true ) );
		$this->assertSame( '', get_post_meta( 300, '_cwchoice_form_of', true ) );
		$this->assertNull( ( new CheckRecords( DefinitionStore::database() ) )->load( 'interrupted' ) );
	}

	#[Group( 'Q13' )]
	public function test_old_dropdowns_that_were_put_aside_come_back(): void {
		ImportStore::put_all( Vectors::get( 'V21' )->legacy );
		wp_set_current_user( (int) username_exists( 'manager' ) );
		ImportStore::prepare( 850 )->activate( 850 );
		$lamp = ImportStore::raw( 800, ImportStore::LEGACY );
		$mat  = ImportStore::raw( 850, ImportStore::BACKUP );
		$this->assertIsString( $mat );

		// By default everything stays, also what was put aside.
		$this->assertFalse( Worker::run( 'uninstall' )['cleanup'] );
		$this->assertSame( array( null, $mat ), array( ImportStore::raw( 850, ImportStore::LEGACY ), ImportStore::raw( 850, ImportStore::BACKUP ) ) );

		// The other plugin has stored something new on the lamp, which counts more than what was put aside.
		add_post_meta( 800, ImportStore::BACKUP, 'older' );
		add_post_meta( 850, ImportStore::LEGACY, array() );
		Worker::run( 'set_settings', array( array( 'delete_on_uninstall' => true ) ) );
		Worker::run( 'uninstall' );
		wp_cache_flush();

		$this->assertSame( array( $mat, null, null ), array( ImportStore::raw( 850, ImportStore::LEGACY ), ImportStore::raw( 850, ImportStore::BACKUP ), ImportStore::raw( 850, Records::META ) ) );
		$this->assertSame( array( $lamp, 'older' ), array( ImportStore::raw( 800, ImportStore::LEGACY ), ImportStore::raw( 800, ImportStore::BACKUP ) ) );
		$this->assertFalse( get_option( WorkingImport::OPTION ) );
	}

	public function test_each_site_of_a_network_has_its_own_tables_and_its_own_choice(): void {
		$this->assertTrue( Worker::run( 'create_network' ) );
		$second = Worker::run( 'add_site', array( '/two/' ), '/' );
		$third  = Worker::run( 'add_site', array( '/three/' ), '/' );
		$this->assertSame( array( 2, 3 ), array( $second, $third ) );

		// Loading a site is enough to give it its tables.
		$this->assertSame( array( Schema::TABLES, '7' ), array_values( array_slice( Worker::run( 'state', array(), '/two/' ), 0, 2 ) ) );
		$this->assertSame( Schema::TABLES, Worker::run( 'state', array(), '/three/' )['tables'] );

		Worker::run( 'create_definition', array( 'cable@7' ), '/two/' );
		$this->assertNull( \Casoware\CustomChoices\Tests\Support\DefinitionStore::open()->find( 'cable' ) );

		$this->assertSame( array(), Worker::run( 'delete_site', array( 3 ), '/' ) );

		Worker::run( 'set_settings', array( array( 'delete_on_uninstall' => true ) ), '/two/' );
		$first = Worker::run( 'uninstall', array( true ), '/' );
		$this->assertSame( array( false, Schema::TABLES, '7' ), array( $first['cleanup'], $first['tables'], $first['version'] ) );

		$sites = Worker::run( 'state_of', array( 2 ), '/' );
		$this->assertSame( array( array(), false, false, array() ), array_values( $sites ) );
	}
}
