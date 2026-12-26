<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Product_Simple;

/**
 * A product with required choices of its own can be neither offered nor added: nobody would be asked for them. The
 * author learns it before publishing, from either side, and only where a shopper would be refused.
 */
final class OwnItemsTest extends StoreTestCase {
	private const BASE = '/casoware-custom-choices/v1/definitions';

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
	}

	/**
	 * @param array<string, mixed> $length  Changes of the only field of the accessory.
	 * @param string|null          $error   Null when a shopper can add the accessory together with the host.
	 */
	#[DataProvider( 'links' )]
	public function test_a_problem_is_reported_where_the_quote_refuses( string $link, array $length, ?string $error ): void {
		self::ask( array( array( 'productId' => 300 ) ), $length );
		$document = self::cable( $link );
		$cable    = DefinitionStore::open()->create( 'Cable', $document );
		$expected = null === $error ? array() : array( array( $error, 'offer', 300 ) );

		$this->assertSame( $expected, $this->problems( 'cable', $document ) );
		$this->assertSame( null === $error ? 200 : 422, $this->publish( $cable )['status'] );

		if ( null !== $error ) {
			DefinitionStore::open()->publish( 'cable', $cable->lock_version, null );
		}

		$this->assertSame( null === $error, LiveCart::quotes()->quote( Selections::cable() )->is_valid() );
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, string|null}>
	 */
	public static function links(): array {
		return array(
			'independent, required' => array( 'independent', array(), 'component_only_detach' ),
			'independent, optional' => array( 'independent', array( 'required' => false ), null ),
			'shopper, required'     => array( 'shopper', array(), 'required_choices' ),
			'shopper, optional'     => array( 'shopper', array( 'required' => false ), null ),
			'linked, required'      => array( 'linked', array(), 'required_choices' ),
			'linked, optional'      => array( 'linked', array( 'required' => false ), null ),
		);
	}

	/** The author reads which product it is and what to do, in every place that publishes. */
	public function test_the_author_learns_what_to_do(): void {
		$cable = DefinitionStore::publish( 'cable@7', array( 'nodes' => self::nodes( 'independent' ) ) );
		$this->move( $cable->key, 'paused' );
		self::ask( array( array( 'productId' => 300 ) ) );

		foreach ( array(
			$this->publish( DefinitionStore::open()->find( 'cable' ), 7 ),
			$this->move( 'cable', 'published' ),
		) as $refused ) {
			$this->assertSame( array( 422, 'cwchoice_component_only_detach' ), array( $refused['status'], $refused['code'] ) );
			$this->assertSame( array( 'Adapter', 'offer', 300 ), array( $refused['problems'][0]['name'], $refused['problems'][0]['path'], $refused['problems'][0]['productId'] ) );

			foreach ( array( $refused['message'], $refused['issues'][0]['message'], $refused['problems'][0]['message'] ) as $text ) {
				$this->assertSame( '"Adapter" has required choices of its own. Nobody would be asked for them here, so it cannot be offered or added with another product. Take it out, or make its choices optional. If this definition is what asks for them, you can also exclude the product under "But never for".', $text );
			}
		}

		// What is only sold as a part has another way out.
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );
		$this->assertStringContainsString( 'sold only as a part', $this->move( 'cable', 'published' )['message'] );
	}

	/** The choices belong to the variable product, and one of its variations is offered. */
	public function test_a_variation_has_the_choices_of_its_product(): void {
		$this->patch_catalog( array( 100 => array( 'salesMode' => 'both' ) ) );
		$variation = array(
			'productId'   => 100,
			'variationId' => 101,
			'attributes'  => (object) array( 'pa_finish' => 'black' ),
		);
		$offer     = DefinitionStore::fixture(
			'cable@7',
			array(
				'nodes'   => self::nodes( 'independent', array( $variation ) ),
				'targets' => self::targets( array( array( 'productId' => 850 ) ) ),
			)
		);
		$guide     = self::guide( array( array( 'productId' => 100 ) ) );
		$cable     = DefinitionStore::open()->create( 'Cable', $offer );
		$stored    = DefinitionStore::open()->create( 'Guide', $guide );
		$this->assertSame( array(), $this->problems( 'cable', $offer ) );

		DefinitionStore::open()->publish( 'cable', $cable->lock_version, null );
		$this->assertSame( array( array( 'component_only_detach', 'cable/offer', 101 ) ), $this->problems( 'guide', $guide ) );

		DefinitionStore::open()->publish( 'guide', $stored->lock_version, null );
		$this->assertSame( array( array( 'component_only_detach', 'offer', 101 ) ), $this->problems( 'cable', $offer ) );
	}

	/** Nobody can say what applies to the accessory. That is no "nothing", whatever the link. */
	#[DataProvider( 'every_link' )]
	public function test_an_accessory_whose_definition_is_damaged( string $link ): void {
		self::ask( array( array( 'productId' => 300 ) ) );
		$cable = DefinitionStore::open()->create( 'Cable', self::cable( $link ) );
		DefinitionStore::database()->run( 'UPDATE %i SET document = LEFT( document, 40 )', Database::table( 'revisions' ) );

		$found = $this->validate( 'cable', self::cable( $link ) )['problems'];
		$this->assertSame( array( array( 'offer', 300 ) ), array_map( static fn( array $one ): array => array( $one['path'], $one['productId'] ), $found ) );
		$this->assertStringContainsString( 'damaged', $found[0]['message'] );
		$this->assertContains( 'required_choices', array_column( $this->rest( 'GET', '/casoware-custom-choices/v1/products/search', array( 'ids' => '300' ) )->get_data()['items'][0]['problems'], 'error' ) );

		DefinitionStore::open()->publish( 'cable', $cable->lock_version, null );
		$this->assertFalse( LiveCart::quotes()->quote( Selections::cable() )->is_valid() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function every_link(): array {
		return array(
			'independent' => array( 'independent' ),
			'shopper'     => array( 'shopper' ),
			'linked'      => array( 'linked' ),
		);
	}

	/** The definition asks for something at its own accessory. */
	public function test_a_definition_that_stands_in_its_own_way(): void {
		$document = DefinitionStore::fixture(
			'cable@7',
			array(
				'nodes'   => self::nodes( 'independent' ),
				'targets' => self::targets( array( array( 'productId' => 100 ), array( 'productId' => 300 ) ) ),
			)
		);
		DefinitionStore::open()->create( 'Cable', $document );

		$this->assertSame( array( array( 'component_only_detach', 'offer', 300 ) ), $this->problems( 'cable', $document ) );
	}

	/**
	 * The accessory gets required choices after it is already offered.
	 *
	 * @param array<string, mixed> $target
	 */
	#[DataProvider( 'targets_of_the_accessory' )]
	public function test_required_choices_for_a_product_that_is_offered_elsewhere( array $target ): void {
		wp_set_object_terms( 300, 'accessories', 'product_cat' );
		$target = isset( $target['category'] ) ? array( 'category' => get_term_by( 'slug', 'accessories', 'product_cat' )->term_id ) : $target;
		$offer  = DefinitionStore::publish( 'cable@7', array( 'nodes' => self::nodes( 'independent' ) ) );
		$guide  = self::guide( array( $target ) );
		$draft  = DefinitionStore::open()->create( 'Guide', $guide );

		$this->assertSame( array( array( 'component_only_detach', 'cable/offer', 300 ) ), $this->problems( 'guide', $guide ) );
		$this->assertSame( 422, $this->publish( $draft )['status'] );
		$this->assertSame( array(), $this->problems( 'guide', self::guide( array( $target ), array( 'required' => false ) ) ) );

		// Not for sale at the moment. It is looked at again when somebody resumes it.
		$this->move( 'cable', 'paused' );
		$this->assertSame( array(), $this->problems( 'guide', $guide ) );
		$this->move( 'cable', 'published' );

		// Tied to the host, it is no better: its choices would be missing in the order.
		$stored = DefinitionStore::open()->find( 'cable' );
		$stored = DefinitionStore::open()->save_draft( 'cable', $stored->lock_version, 'Workbench cable', self::cable( 'linked' ) );
		$tied   = DefinitionStore::open()->publish( 'cable', $stored->lock_version, $offer->published_revision );
		$this->assertSame( array( array( 'required_choices', 'cable/offer', 300 ) ), $this->problems( 'guide', $guide ) );
		$this->assertStringStartsWith( '"Adapter" belongs to the published definition "Workbench cable"', $this->validate( 'guide', $guide )['problems'][0]['message'] );

		// Out of the other definition, it can ask for something.
		$stored = DefinitionStore::open()->save_draft( 'cable', $tied->lock_version, 'Workbench cable', DefinitionStore::fixture( 'cable@7', array( 'nodes' => self::nodes( 'linked', array( array( 'productId' => 850 ) ) ) ) ) );
		DefinitionStore::open()->publish( 'cable', $stored->lock_version, $tied->published_revision );
		$this->assertSame( array(), $this->problems( 'guide', $guide ) );
		$this->assertSame( 200, $this->publish( $draft )['status'] );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function targets_of_the_accessory(): array {
		return array(
			'by product'  => array( array( 'productId' => 300 ) ),
			'by category' => array( array( 'category' => 0 ) ),
		);
	}

	/** Whoever did not cause it can still publish something else for the product. */
	public function test_a_product_that_already_asks_for_something_stops_nobody(): void {
		DefinitionStore::publish( 'cable@7', array( 'nodes' => self::nodes( 'independent' ) ) );
		self::ask( array( array( 'productId' => 300 ) ) );
		$note = self::guide( array( array( 'productId' => 300 ) ), array( 'id' => 'note', 'required' => false ), 'note' ); // phpcs:ignore WordPress.Arrays -- Short.
		DefinitionStore::open()->create( 'Note', $note );

		$this->assertSame( array(), $this->problems( 'note', $note ) );
	}

	/** Many accessories, and many products that are accessories elsewhere, are read together. */
	public function test_the_number_of_products_does_not_matter(): void {
		$counts = array();

		foreach ( array( 2, 40 ) as $size ) {
			$products = array();

			for ( $made = 0; $made < $size; $made++ ) {
				$product = new WC_Product_Simple();
				$product->set_name( "Accessory $size-$made" );
				$product->set_sku( "ACC-$size-$made" );
				$product->set_regular_price( '5' );
				$product->update_meta_data( '_cwchoice_sales_mode', 'both' );
				$products[] = $product->save();
			}

			$targets = array_map( static fn( int $id ): array => array( 'productId' => $id ), $products );
			$offer   = DefinitionStore::fixture(
				'cable@7',
				array(
					'id'    => "offer-$size",
					'nodes' => self::nodes( 'independent', $targets ),
				)
			);
			$guide   = self::guide( $targets, array(), "guide-$size" );
			$stored  = DefinitionStore::open()->create( 'Guide', $guide );
			DefinitionStore::open()->publish( "guide-$size", $stored->lock_version, null );
			DefinitionStore::open()->create( 'Offer', $offer );

			$counts[ $size ][] = $this->statements( "offer-$size", $offer, $size );
			DefinitionStore::open()->pause( "guide-$size", $stored->lock_version + 1 );
			$stored = DefinitionStore::open()->find( "offer-$size" );
			DefinitionStore::open()->publish( "offer-$size", $stored->lock_version, null );
			$counts[ $size ][] = $this->statements( "guide-$size", $guide, $size );
			DefinitionStore::open()->pause( "offer-$size", $stored->lock_version + 1 );
		}

		$this->assertSame( $counts[2], $counts[40] );
	}

	private function statements( string $key, string $document, int $problems ): int {
		wp_cache_flush();
		$before = $GLOBALS['wpdb']->num_queries;
		$found  = $this->problems( $key, $document );
		$count  = $GLOBALS['wpdb']->num_queries - $before;
		$this->assertCount( $problems, $found );

		return $count;
	}

	/**
	 * Give products a field that has to be answered.
	 *
	 * @param list<array<string, mixed>> $targets
	 * @param array<string, mixed>       $changes Of the field.
	 */
	private static function ask( array $targets, array $changes = array() ): StoredDefinition {
		$stored = DefinitionStore::open()->create( 'Guide', self::guide( $targets, $changes ) );

		return DefinitionStore::open()->publish( 'guide', $stored->lock_version, null );
	}

	/**
	 * @param list<array<string, mixed>> $targets
	 * @param array<string, mixed>       $changes
	 */
	private static function guide( array $targets, array $changes = array(), string $id = 'guide' ): string {
		$field = $changes + array(
			'id'       => 'engraving',
			'kind'     => 'field',
			'type'     => 'text',
			'label'    => 'Engraving',
			'required' => true,
		);

		return DefinitionStore::fixture(
			'cable@7',
			array(
				'id'      => $id,
				'nodes'   => array( (object) $field ),
				'rules'   => array(),
				'targets' => self::targets( $targets ),
			)
		);
	}

	private static function cable( string $link ): string {
		return DefinitionStore::fixture( 'cable@7', array( 'nodes' => self::nodes( $link ) ) );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 * @return list<object>
	 */
	private static function nodes( string $link, array $products = array( array( 'productId' => 300 ) ) ): array {
		$nodes                      = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes );
		$nodes[3]->link             = $link;
		$nodes[3]->source->products = array_map( static fn( array $product ): object => (object) $product, $products );

		return $nodes;
	}

	/**
	 * @param list<array<string, mixed>> $included
	 */
	private static function targets( array $included ): object {
		return (object) array(
			'include' => array_map( static fn( array $target ): object => (object) $target, $included ),
			'exclude' => array(),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validate( string $key, string $document ): array {
		$response = $this->rest( 'POST', self::BASE . "/$key/validate", array( 'document' => $document ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * @return list<array{string, string, int}>
	 */
	private function problems( string $key, string $document ): array {
		return array_map( static fn( array $one ): array => array( $one['error'], $one['path'], $one['productId'] ), $this->validate( $key, $document )['problems'] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function publish( StoredDefinition $stored, ?int $expected = null ): array {
		return $this->send(
			"/{$stored->key}/publish",
			array(
				'lockVersion'      => $stored->lock_version,
				'expectedRevision' => $expected,
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function move( string $key, string $to ): array {
		return $this->send(
			"/$key/status",
			array(
				'lockVersion' => DefinitionStore::open()->find( $key )?->lock_version,
				'to'          => $to,
			)
		);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function send( string $path, array $body ): array {
		$response = $this->rest( 'POST', self::BASE . $path, $body );

		return array( 'status' => $response->get_status() ) + $response->get_data();
	}
}
