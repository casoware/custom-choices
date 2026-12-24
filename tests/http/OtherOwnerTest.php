<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Import\DocumentBuilder;
use Casoware\CustomChoices\Import\Records;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

/** The library while the other plugin is active: it gives no product a second owner of its prices. */
#[Group( 'Q13' )]
final class OtherOwnerTest extends HttpTestCase {
	private const ROUTES = '/wp-json/casoware-custom-choices/v1/definitions/';

	private Shopper $staff;

	private string $nonce;

	protected function setUp(): void {
		self::setUpBeforeClass();
		ImportStore::put_all( Vectors::get( 'V21' )->legacy );
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->staff = $this->shopper();
		$this->staff->log_in( 'manager' );
		$this->nonce = $this->staff->get( '/wp-admin/admin-ajax.php?action=rest-nonce' )->body;
	}

	public function test_a_definition_written_by_hand_is_refused_while_the_other_plugin_is_active(): void {
		$stored = DefinitionStore::open()->create( 'Note', $this->note( array( 'productId' => 850 ) ) );

		// Without the other plugin nobody charges for the old dropdowns.
		$this->assertSame( array(), $this->owned( $this->validate( $stored ) ) );

		$this->use_double( 'price_owner' );
		$this->assertSame( array( 850 ), $this->owned( $this->validate( $stored ) ) );
		$answer = $this->send( 'note/publish', $stored, array( 'expectedRevision' => null ) );
		$this->assertSame( 422, $answer->status );
		$this->assertSame( array( 850 ), $this->owned( Json::decode( $answer->body, null, 32 ) ) );
		$this->assertStringContainsString( 'Another plugin already charges for options of this product.', $answer->body );
		$this->assertEquals( $stored, $this->read( 'note' ) );

		// The whole store without this product, and without the other one that has dropdowns.
		$hosts = array_map( static fn( string $id ): object => (object) array( 'productId' => (int) $id ), array_column( Vectors::get( 'V21' )->legacy['groups'], 'host' ) );
		$other = DefinitionStore::open()->save_draft( 'note', $stored->lock_version, 'Note', $this->note( array( 'all' => true ), $hosts ) );
		$this->assertSame( array(), $this->owned( $this->validate( $other ) ) );
	}

	public function test_an_old_revision_does_not_come_back_beside_the_old_dropdowns(): void {
		$this->use_double( 'price_owner' );
		ImportStore::prepare( 850 );
		$this->assertTrue( Worker::run( 'switch_import', array( 'activate', 850 ) ), 'The import gives the product to its definition.' );
		$this->assertTrue( Worker::run( 'switch_import', array( 'roll_back', 850 ) ) );

		$key    = DocumentBuilder::key( 850 );
		$stored = $this->read( $key );
		$this->assertSame( DefinitionStatus::Paused, $stored->status );
		$body = array(
			'expectedRevision' => $stored->published_revision,
			'toRevision'       => 1,
		);

		$answer = $this->send( "$key/rollback", $stored, $body );
		$this->assertSame( array( 850 ), $this->owned( Json::decode( $answer->body, null, 32 ) ), $answer->body );
		$this->assertEquals( $stored, $this->read( $key ) );

		// With the dropdowns gone it may. A definition that is paused then cannot be resumed when they are there again.
		$dropdowns = ImportStore::raw( 850, ImportStore::LEGACY );
		delete_post_meta( 850, ImportStore::LEGACY );
		$answer = $this->send( "$key/rollback", $stored, $body );
		$this->assertSame( 200, $answer->status, $answer->body );
		$this->assertSame( 200, $this->send( "$key/status", $this->read( $key ), array( 'to' => 'paused' ) )->status );
		ImportStore::put( 850, (string) $dropdowns );
		$stored = $this->read( $key );
		$answer = $this->send( "$key/status", $stored, array( 'to' => 'published' ) );
		$this->assertSame( array( 850 ), $this->owned( Json::decode( $answer->body, null, 32 ) ), $answer->body );
		$this->assertEquals( $stored, $this->read( $key ) );
	}

	/** The review said that there is none, and one came later. */
	public function test_the_switch_does_not_take_a_product_from_a_group_for_many(): void {
		$this->use_double( 'price_owner' );
		ImportStore::prepare( 850 );
		$old   = ImportStore::raw( 850, ImportStore::LEGACY );
		$group = wp_insert_post(
			array(
				'post_type'   => 'global_product_addon',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $group, '_all_products', '1' );

		$this->assertIsString( Worker::run( 'switch_import', array( 'activate', 850 ) ) );
		wp_cache_flush();
		$this->assertSame( array( $old, null ), array( ImportStore::raw( 850, ImportStore::LEGACY ), ImportStore::raw( 850, Records::BACKUP ) ) );
		$this->assertSame( DefinitionStatus::Draft, $this->read( DocumentBuilder::key( 850 ) )->status );
	}

	/** @param array<string, mixed> $body */
	private function send( string $route, StoredDefinition $stored, array $body ): Response {
		$body    = (string) wp_json_encode( $body + array( 'lockVersion' => $stored->lock_version ) );
		$headers = array(
			'X-WP-Nonce'   => $this->nonce,
			'Content-Type' => 'application/json',
		);

		return Shopper::parallel( array( $this->staff->request( 'POST', self::ROUTES . $route, $body, $headers ) ) )[0];
	}

	private function validate( StoredDefinition $stored ): stdClass {
		$answer = $this->send( "$stored->key/validate", $stored, array( 'document' => $stored->draft ) );
		$this->assertSame( 200, $answer->status, $answer->body );

		return Json::decode( $answer->body, null, 32 );
	}

	/** @return list<int> */
	private function owned( stdClass $answer ): array {
		return array_column( array_filter( $answer->problems, static fn( stdClass $problem ): bool => 'owner_conflict' === $problem->error ), 'productId' );
	}

	private function read( string $key ): StoredDefinition {
		wp_cache_flush();

		return DefinitionStore::open()->find( $key );
	}

	/**
	 * @param array<string, mixed> $target
	 * @param list<object>         $excluded
	 */
	private function note( array $target, array $excluded = array() ): string {
		return DefinitionStore::fixture(
			'cable@7',
			array(
				'id'       => 'note',
				'revision' => null,
				'nodes'    => array( json_decode( '{"id":"note","kind":"field","type":"text","label":"Note"}' ) ),
				'rules'    => array(),
				'targets'  => (object) array(
					'include' => array( (object) $target ),
					'exclude' => $excluded,
				),
			)
		);
	}
}
