<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\OtherOwners;
use Casoware\CustomChoices\Catalog\OwnerConflicts;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\Targets;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\WaitingOwner;
use Closure;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which products have a second owner of their prices, what a quote says then, and what it costs to know. The web
 * requests are in the suite "http", because this process does not have the other plugin.
 */
#[Group( 'Q13' )]
final class OwnerConflictsTest extends StoreTestCase {
	/** @var list<list<int>> What the quotes asked, one entry for each question. */
	private array $asked = array();

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'mat@1' );
		DefinitionStore::publish( 'lamp@1' );
	}

	public function test_only_a_product_with_both_is_in_conflict(): void {
		$conflicts = self::conflicts();
		$this->put_dropdowns( 850, 300 );

		$this->assertSame( array( 850 => true ), $conflicts->among( array( 300, 800, 850 ) ) );
		$answers = $this->quotes()->need_configuration( array_map( static fn( int $id ): array => array( $id, null ), array_combine( array( 300, 800, 850 ), array( 300, 800, 850 ) ) ) );
		$this->assertSame( array( false, true ), array( $answers[300], $answers[800] ) );
		$this->assertTrue( $answers[850] instanceof UnclearHost && $answers[850]->is_owned() );
		$this->assertSame( array( array( 800, 850 ) ), $this->asked, 'A product without a definition is not looked at.' );
		$this->assertSame( 'owner_conflict', $this->quotes()->form( 850 )->issues[0]->error->value );
		$this->assertTrue( $this->quotes()->form( 800 )->plan instanceof \Casoware\CustomChoices\Engine\Plan );
	}

	/** A definition for one variation says nothing about the others: they stay with the other plugin. */
	public function test_a_variation_without_a_definition_is_sold_as_before(): void {
		DefinitionStore::publish( 'cable@7', array( 'targets' => json_decode( '{"include":[{"productId":100,"variationId":101}],"exclude":[]}' ) ) );
		$this->put_dropdowns( 100 );

		$this->assertSame( array( 100 => false ), self::conflicts()->among( array( 100 ) ) );
		list( $with, $without ) = $this->quotes()->need_configuration( array( array( 100, 101 ), array( 100, 102 ) ) );
		$this->assertInstanceOf( UnclearHost::class, $with );
		$this->assertFalse( $without );
	}

	/**
	 * Publishing compares the choices before and after, and the import publishes while the old dropdowns are still there.
	 * The conflict may not hide from it what a product needs.
	 */
	public function test_publishing_learns_what_a_product_in_conflict_needs(): void {
		$this->put_dropdowns( 800, 850 );
		$hosts = array( array( 800, null ), array( 850, null ) );

		$this->assertSame( array( true, false ), $this->quotes()->need_configuration( $hosts, null, true ) );
		$this->assertSame( array(), $this->asked );
	}

	/** A long cart needs as many statements to find the owners as a short one, and a later question is answered anew. */
	public function test_the_groups_of_a_cart_are_asked_about_together(): void {
		$this->patch_catalog(
			array(
				810 => array(
					'manageStock' => true,
					'stock'       => 50,
				),
			)
		);
		$groups = array();

		foreach ( range( 1, 4 ) as $number ) {
			$groups[] = LiveCart::add( Selections::lamp( 1, 'fitted' ) );
		}

		$groups[] = LiveCart::add( self::mat() );
		$quotes   = $this->quotes();
		$again    = static fn( int $index ): Offer => $quotes->again( $groups[ $index ]->selection, $groups[ $index ]->id );

		$this->assertSame( array( array(), array(), array(), array(), array() ), array_map( static fn( int $index ): array => $again( $index )->issues, array_keys( $groups ) ) );
		$this->assertSame( array( array( 800, 850 ) ), $this->asked );

		$this->put_dropdowns( 850 );
		$this->assertSame( 'owner_conflict', $again( 4 )->issues[0]->error->value );
		$this->assertSame( array(), $again( 0 )->issues );
		$this->assertCount( 2, $this->asked );

		delete_post_meta( 850, ImportStore::LEGACY );
		$this->assertSame( array(), $again( 4 )->issues, 'The way out counts at once.' );
	}

	/** The buttons of a list, and the rows of a cart without groups. */
	public function test_many_hosts_need_no_more_statements_than_one(): void {
		DefinitionStore::publish( 'cable@7', array( 'targets' => json_decode( '{"include":[{"all":true}],"exclude":[{"productId":800},{"productId":850}]}' ) ) );
		$this->put_dropdowns( 300 );
		$this->quotes()->need_configuration( array( array( 300, null ) ) );
		$counts = array();

		foreach ( array( array( 300 ), array( 300, 400, 500, 810 ) ) as $ids ) {
			$this->asked = array();
			$quotes      = $this->quotes();
			$owner       = new WaitingOwner();
			$hosts       = array_map( static fn( int $id ): array => array( $id, null ), $ids );
			wp_cache_flush();
			$counts['all'][] = count( $this->statements( static fn() => $quotes->need_configuration( $hosts ) ) );
			$this->assertSame( array( $ids ), $this->asked );
			$counts['owners'][] = count( $this->statements( static fn() => $owner->charging_for( $ids ) ) );
		}

		$this->assertLessThanOrEqual( 5, max( $counts['owners'] ) );
		$this->assertLessThanOrEqual( 25, max( $counts['all'] ), (string) wp_json_encode( $counts ) );
	}

	/** This process does not have the class: the plugin asks the store nothing about it. */
	public function test_without_the_other_plugin_nothing_is_read(): void {
		$this->put_dropdowns( 850 );
		$conflicts = new OwnerConflicts( DefinitionStore::database(), new ActiveOwner( DefinitionStore::database() ) );
		$seen      = $this->statements(
			function () use ( $conflicts ): void {
				$this->assertSame( array(), $conflicts->among( array( 800, 850 ) ) );
				$this->assertSame( array(), LiveCart::quotes()->form( 850 )->issues );
				$this->assertIsString( WC()->cart->add_to_cart( 850 ) );
				do_action( 'woocommerce_check_cart_items' );
			}
		);

		$this->assertSame( array(), preg_grep( '/' . ImportStore::LEGACY . "'|global_product_addon|" . OwnerConflicts::OPTION . '/', $seen ) );
	}

	public function test_a_conflict_is_logged_once_until_it_was_solved(): void {
		$log   = array();
		$first = null;
		add_filter(
			'woocommerce_logger_log_message',
			static function ( string $message, string $level, array $context, object $handler ) use ( &$log, &$first ): string {
				// WooCommerce asks for each of its handlers.
				$first ??= $handler::class;

				if ( $first === $handler::class ) {
					$log[] = $message;
				}

				return $message;
			},
			10,
			4
		);
		$this->put_dropdowns( 850 );

		foreach ( range( 1, 3 ) as $time ) {
			$this->quotes()->quote( self::mat() );
			$this->quotes()->need_configuration( array( array( 850, null ) ) );
			wp_cache_flush();
		}

		$this->assertCount( 1, $log, implode( "\n", $log ) );
		$this->assertStringStartsWith( 'Nobody can buy product 850: ', $log[0] );
		$this->assertSame( array( 850 ), self::conflicts()->open() );

		delete_post_meta( 850, ImportStore::LEGACY );
		$this->assertSame( array(), self::conflicts()->open() );
		$this->assertFalse( get_option( OwnerConflicts::OPTION ) );

		$this->put_dropdowns( 850 );
		$this->quotes()->quote( self::mat() );
		$this->assertCount( 2, $log );
	}

	/** A group for many products can reach the whole store. */
	public function test_the_list_of_products_ends(): void {
		$conflicts = self::conflicts();
		$conflicts->note( range( 1, 2 * OwnerConflicts::MOST ) );
		$this->assertCount( OwnerConflicts::MOST, get_option( OwnerConflicts::OPTION ) );
		$this->assertSame( array(), preg_grep( '/' . OwnerConflicts::OPTION . '/', preg_grep( '/^\s*(UPDATE|INSERT)/', $this->statements( static fn() => $conflicts->note( array( 5000 ) ) ) ) ) );
	}

	/** Staff can look at what they are about to publish. Publishing it is refused. */
	public function test_a_preview_shows_the_choices_all_the_same(): void {
		$this->put_dropdowns( 850 );
		$stored  = DefinitionStore::open()->find( 'mat' );
		$preview = $this->quotes()->preview( DefinitionStore::open()->upcoming( $stored ), 850, null, array(), 1, null, '' );

		$this->assertSame( array(), $preview['issues'] );
	}

	private static function conflicts(): OwnerConflicts {
		return new OwnerConflicts( DefinitionStore::database(), new WaitingOwner() );
	}

	private function quotes(): QuoteService {
		$database = DefinitionStore::database();
		$owners   = new class( function ( array $ids ): void {
			$this->asked[] = $ids;
		} ) implements OtherOwners {
			public function __construct( private readonly Closure $listen ) {}

			public function charging_for( array $product_ids ): array {
				( $this->listen )( $product_ids );
				return ( new WaitingOwner() )->charging_for( $product_ids );
			}
		};

		return new QuoteService( new Targets( $database ), new SnapshotBuilder( $database ), new Evaluator(), $owners, new OwnerConflicts( $database, $owners ) );
	}

	/** The mat with a loose clip. */
	private static function mat(): string {
		return '{"hostId":850,"quantity":1,"definitionRevision":"mat@1","attributes":{},"answers":{"mounting":"loose"},"choices":[]}';
	}

	private function put_dropdowns( int ...$ids ): void {
		foreach ( $ids as $id ) {
			ImportStore::put( $id, array( ImportStore::group( \Casoware\CustomChoices\Tests\Support\Vectors::get( 'V21' )->legacy['groups'][0] ) ) );
		}
	}

	/**
	 * @return list<string>
	 */
	private function statements( Closure $code ): array {
		$seen  = array();
		$count = static function ( string $sql ) use ( &$seen ): string {
			$seen[] = $sql;
			return $sql;
		};
		add_filter( 'query', $count );
		$code();
		remove_filter( 'query', $count );

		return $seen;
	}
}
