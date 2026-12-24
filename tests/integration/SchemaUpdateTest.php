<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Migrator;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** An update of the tables of a store that already has definitions. */
final class SchemaUpdateTest extends StoreTestCase {
	protected const TRANSACTION = false;

	/** Step 7 adds who changed a definition last. Of the ones that exist, nobody knows. */
	public function test_step_7_changes_nothing_but_the_new_column(): void {
		$this->act_as( 'manager' );
		$definitions = DefinitionStore::open();
		$definitions->create( 'Mat', DefinitionStore::fixture( 'mat@1' ) );
		$cable = DefinitionStore::publish( 'cable@7' );
		$definitions->save_draft( 'cable', $cable->lock_version, 'Edited', DefinitionStore::fixture( 'cable@7', array( 'priority' => 5 ) ) );
		$definitions->pause( 'lamp', DefinitionStore::publish( 'lamp@1' )->lock_version );

		DefinitionStore::database()->run( 'ALTER TABLE %i DROP COLUMN updated_by', Database::table( 'definitions' ) );
		$before = self::rows();
		$this->assertSame( array( 'cable', 'lamp', 'mat' ), array_column( $before['definitions'], 'definition_key' ) );
		$this->assertArrayNotHasKey( 'updated_by', $before['definitions'][0] );

		self::update();
		$after = self::rows();
		$this->assertSame( array( '0', '0', '0' ), array_column( $after['definitions'], 'updated_by' ) );
		$this->assertSame( $before, self::without_editor( $after ) );

		$items = array_column( $this->rest( 'GET', '/casoware-custom-choices/v1/definitions' )->get_data()['items'], null, 'key' );
		$this->assertEquals(
			array(
				'cable' => array( 'published', 'manager', '' ),
				'lamp'  => array( 'paused', 'manager', '' ),
				'mat'   => array( 'draft', 'manager', '' ),
			),
			array_map( static fn( array $item ): array => array( $item['status'], $item['owner']['name'], $item['lastChangeBy'] ), $items )
		);

		// A process can die after the statement and before the number of the step is written.
		$cable = $definitions->find( 'cable' );
		$this->assertSame( DefinitionStatus::Paused, $definitions->pause( 'cable', $cable->lock_version )->status );
		$changed = self::rows();
		$this->assertSame( array( (string) get_current_user_id(), '0', '0' ), array_column( $changed['definitions'], 'updated_by' ) );
		self::update();
		$this->assertSame( $changed, self::rows() );
	}

	private static function update(): void {
		update_option( Migrator::OPTION, '6' );
		self::assertTrue( ( new Migrator( DefinitionStore::database(), new Leases() ) )->migrate() );
		self::assertSame( '7', get_option( Migrator::OPTION ) );
	}

	/**
	 * @return array<string, list<array<string, ?string>>>
	 */
	private static function rows(): array {
		$rows = array();

		foreach ( array(
			'definitions' => 'definition_key',
			'revisions'   => 'definition_id',
			'refs'        => 'occurrence',
			'scopes'      => 'definition_id',
		) as $table => $order ) {
			$rows[ $table ] = DefinitionStore::database()->rows( 'SELECT * FROM %i ORDER BY %i', Database::table( $table ), $order );
		}

		return $rows;
	}

	/**
	 * @param array<string, list<array<string, ?string>>> $rows
	 * @return array<string, list<array<string, ?string>>>
	 */
	private static function without_editor( array $rows ): array {
		$rows['definitions'] = array_map( static fn( array $row ): array => array_diff_key( $row, array( 'updated_by' => true ) ), $rows['definitions'] );

		return $rows;
	}
}
