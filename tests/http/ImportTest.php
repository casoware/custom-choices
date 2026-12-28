<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Import\DocumentBuilder;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\Records;
use Casoware\CustomChoices\Import\Switchover;
use Casoware\CustomChoices\Rest\ProductsCreation;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The switch of an imported product between processes: killed ones, simultaneous ones, and the other plugin itself. */
#[Group( 'Q13' )]
final class ImportTest extends HttpTestCase {
	private Importer $importer;

	private string $original;

	protected function setUp(): void {
		self::setUpBeforeClass();
		ImportStore::put_all( Vectors::get( 'V21' )->legacy );
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->importer = ImportStore::prepare( 850 );
		$this->original = (string) ImportStore::raw( 850, ImportStore::LEGACY );
	}

	/**
	 * @return array<string, array{string, string, bool, bool}> Way, statement, whether the process dies after it, and
	 *         whether the switch has happened then.
	 */
	public static function deaths(): array {
		return array(
			'before the note'                      => array( 'activate', Records::META, false, false ),
			'after the note'                       => array( 'activate', Records::META, true, false ),
			'at the start'                         => array( 'activate', 'START TRANSACTION', true, false ),
			'published, old dropdowns still there' => array( 'activate', Records::BACKUP, false, false ),
			'both done and not committed'          => array( 'activate', Records::BACKUP, true, false ),
			'before the commit'                    => array( 'activate', 'COMMIT', false, false ),
			'after the commit'                     => array( 'activate', 'COMMIT', true, true ),
			'back: after the note'                 => array( 'roll_back', Records::META, true, false ),
			'back: definition out of force'        => array( 'roll_back', "SET meta_key = '_product_addons'", false, false ),
			'back: both done and not committed'    => array( 'roll_back', "SET meta_key = '_product_addons'", true, false ),
			'back: before the commit'              => array( 'roll_back', 'COMMIT', false, false ),
			'back: after the commit'               => array( 'roll_back', 'COMMIT', true, true ),
		);
	}

	#[DataProvider( 'deaths' )]
	public function test_a_process_that_dies_leaves_one_owner( string $way, string $text, bool $after, bool $has_happened ): void {
		if ( 'roll_back' === $way ) {
			$this->importer->activate( 850 );
		}

		$is_new = ( 'activate' === $way ) === $has_happened;
		$this->assertNull( Worker::run( 'switch_import_and_die', array( $way, 850, $text, $after ) ) );
		$this->assert_owner( $is_new );

		// Before anybody looks after it, shoppers already see the owner of the moment.
		$this->assertSame( $is_new, $this->is_offered() );

		// The lease of the dead process ends, and the scheduled action finds nothing half done.
		$this->use_double( 'clock', (string) ( time() + 300 ) );
		Clock::fix( new DateTimeImmutable( '+5 minutes' ) );
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->prefix}actionscheduler_actions SET scheduled_date_gmt = scheduled_date_gmt - INTERVAL 5 MINUTE WHERE hook = %s AND status = 'pending'", Switchover::SETTLE ) );
		$this->run_actions();
		$this->assert_owner( $is_new );
		$this->assertSame( $is_new ? HostState::ACTIVE : HostState::APPLIED, $this->status_of_host() );

		// The user tries again, and goes the other way after that.
		$this->assertSame( ! $has_happened, Worker::run( 'switch_import', array( $way, 850 ) ) );
		$this->assert_owner( 'activate' === $way );
		$this->assertTrue( Worker::run( 'switch_import', array( 'activate' === $way ? 'roll_back' : 'activate', 850 ) ) );
		$this->assert_owner( 'activate' !== $way );
	}

	protected function tearDown(): void {
		Clock::fix( null );
		parent::tearDown();
	}

	public function test_two_people_switch_the_same_product_at_the_same_time(): void {
		foreach ( array( 'activate', 'roll_back', 'activate' ) as $way ) {
			$results = Worker::together( array_map( static fn(): Worker => new Worker( 'switch_import', array( $way, 850 ) ), range( 1, 4 ) ) );
			sort( $results );
			$this->assertSame( array( false, false, false, true ), $results, 'One did it, and the others found it done.' );
			$this->assert_owner( 'activate' === $way );
		}

		wp_cache_flush();
		$events = array_count_values( array_column( $this->importer->states( array( 850 ) )[850]->record->history, 'event' ) );
		$this->assertSame( array( 2, 1 ), array( $events['activated'], $events['rolled_back'] ) );

		for ( $round = 0; $round < 4; $round++ ) {
			Worker::together( array( new Worker( 'switch_import', array( 'roll_back', 850 ) ), new Worker( 'switch_import', array( 'activate', 850 ) ) ) );
			$this->assert_owner( null );
		}
	}

	/** The definition is written already when the database takes everything back. */
	public function test_a_deadlock_during_the_publication_leaves_the_old_dropdowns(): void {
		$file   = sys_get_temp_dir() . '/' . uniqid( 'cwchoice', true );
		$stored = DefinitionStore::open()->find( DocumentBuilder::key( 850 ) );
		$row    = $this->legacy_row();

		$this->assertSame(
			array( true, 'Deadlock found when trying to get lock; try restarting transaction' ),
			Worker::together( array( new Worker( 'block_revision', array( $file, $stored->id, 1, 850 ) ), new Worker( 'switch_import_after', array( $file, 'activate', 850 ) ) ) )
		);
		unlink( $file );
		$this->assert_owner( false );
		$this->assertSame( $row, $this->legacy_row() );
		$this->assertEquals( $stored, DefinitionStore::open()->find( $stored->key ), 'The draft and its lock version are the old ones, too.' );
		$this->assertSame( HostState::APPLIED, $this->status_of_host() );
		$this->assertNull( $this->importer->states( array( 850 ) )[850]->record->pending );

		$this->assertTrue( Worker::run( 'switch_import', array( 'activate', 850 ) ) );
		$this->assert_owner( true );
	}

	/** @return array<string, string> */
	private function legacy_row(): array {
		return $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM %i WHERE post_id = 850 AND meta_key = %s', $GLOBALS['wpdb']->postmeta, ImportStore::LEGACY ), ARRAY_A );
	}

	public function test_the_other_plugin_and_the_definition_never_charge_for_the_same_option(): void {
		$this->use_double( 'price_owner' );

		// Before: the other plugin charges 4.00 for its option.
		$early = $this->shopper();
		$this->add_with_dropdown( $early );
		$this->assertSame( array( 1300 ), $this->prices( $early ) );
		$this->assertNotSame( array(), Log::read( 'price-owner' ) );

		$this->assertSame( 1, $this->importer->open_carts( 850 ) );
		$this->assertTrue( Worker::run( 'switch_import', array( 'activate', 850 ) ) );

		// The cart from before has the option that was chosen in it, once, at the price that the shopper has seen.
		$this->assertSame( array( 1300 ), $this->prices( $early ) );
		$this->assertSame( 200, $this->checkout( $early )->status );
		$this->assertSame( array( '13.00' ), $this->subtotals() );

		// The old form, open in a browser since then, adds the product alone. The option is optional.
		Log::clear();
		$late = $this->shopper();
		$this->add_with_dropdown( $late );
		$this->assertSame( array( 900 ), $this->prices( $late ) );
		$late = $this->shopper();

		// The new form adds the product and its part, and only the definition charges. The product shows both prices.
		$this->add_with_definition( $late );
		$this->assertSame( array( 1300, 0 ), $this->prices( $late ) );
		$this->assertSame( 1300, $this->total( $late ) );
		$this->assertSame( array(), Log::read( 'price-owner' ) );

		// Back: the group in the cart waits, and the old dropdown charges once.
		$this->assertTrue( Worker::run( 'switch_import', array( 'roll_back', 850 ) ) );
		$this->assertNotSame( 200, $this->checkout( $late )->status );

		$next = $this->shopper();
		$this->add_with_dropdown( $next );
		$this->assertSame( array( 1300 ), $this->prices( $next ) );
		$this->assertSame( 200, $this->checkout( $next )->status );
		$this->assertSame( array( '13.00', '13.00' ), $this->subtotals() );
	}

	/** The product has two owners again. Neither sells it, and the cart from before is paid for when one of them is gone. */
	public function test_dropdowns_that_are_saved_again_after_the_switch_stop_the_sale_until_they_are_gone(): void {
		$this->use_double( 'price_owner' );
		$this->assertTrue( Worker::run( 'switch_import', array( 'activate', 850 ) ) );
		$before = $this->shopper();
		$this->add_with_definition( $before );
		$row = array_column( Vectors::get( 'V21' )->legacy['groups'], null, 'host' )['850'];
		ImportStore::put( 850, array( ImportStore::group( $row, array( 'default' => '1' ) ) ) );

		$this->assertSame( array( 1300, 0 ), $this->prices( $before ), 'The other plugin adds nothing to what the definition says.' );
		$this->assertSame( 1300, $this->total( $before ) );
		$this->assertSame( 409, $this->checkout( $before )->status );
		$next = $this->shopper();
		$this->add_with_dropdown( $next );
		$this->assertSame( array(), $this->prices( $next ) );
		$this->assertSame( array(), $this->subtotals() );

		wp_cache_flush();
		delete_post_meta( 850, ImportStore::LEGACY );
		$this->assertSame( 200, $this->checkout( $before )->status );
		$this->assertSame( array( '13.00' ), $this->subtotals() );
		$order = $this->placed_orders()[0];
		$this->assertSame( array( '9.00', '4.00' ), array_map( static fn( \WC_Order_Item $item ): string => wc_format_decimal( $order->get_line_subtotal( $item ), 2 ), array_values( $order->get_items() ) ) );
	}

	/** Parts are created one after the other, here and in the editor. */
	public function test_a_part_waits_for_another_one_and_the_user_can_try_again(): void {
		$group = '90000000000000027';
		$row   = array_column( Vectors::get( 'V21' )->legacy['groups'], null, 'host' )['850'];
		ImportStore::put( 850, array( ImportStore::group( $row ) ) );
		$staff = $this->shopper();
		$staff->log_in( 'manager' );
		$screen = '/wp-admin/admin.php?page=casoware-custom-choices-import&host=850';
		$create = function () use ( $staff, $screen, $group ): string {
			$page = $staff->get( $screen )->body;
			$this->assertSame( 1, preg_match( '/name="do" value="decide">.*?name="_wpnonce" value="(\w+)"/s', $page, $nonce ) );
			$this->assertGreaterThan( 0, preg_match_all( '/name="seen\[' . $group . '\]\[(\d+)\]" value="(\w+)"/', $page, $seen ) );
			$staff->post(
				'/wp-admin/admin-post.php',
				array(
					'action'       => 'cwchoice_import',
					'do'           => 'decide',
					'host'         => 850,
					'_wpnonce'     => $nonce[1],
					'seen'         => array( $group => array_combine( $seen[1], $seen[2] ) ),
					'use'          => array(
						$group => array(
							0 => 'base',
							1 => 'part',
						),
					),
					'supplied'     => array( $group => array( 1 => 'loose' ) ),
					'new'          => array(
						$group => array(
							1 => array(
								'name'  => 'New clip',
								'sku'   => 'NEW-CLIP',
								'price' => '4.00',
							),
						),
					),
					'create'       => "$group:1",
					'cwchoice_end' => '1',
				)
			);
			$this->assertSame( 1, preg_match( '/<div class="notice notice-\w+ inline".*?<\/div>/s', $staff->get( $screen )->body, $notice ) );

			return wp_strip_all_tags( $notice[0] );
		};

		$leases = new Leases();
		$other  = $leases->acquire( ProductsCreation::LEASE, 60 );

		try {
			$said = $create();
			$this->assertStringContainsString( 'Loose: Another save is still running. Please try again in a moment.', $said );
			$this->assertStringContainsString( 'The other decisions are saved.', $said );
			wp_cache_flush();
			$this->assertSame( 0, wc_get_product_id_by_sku( 'NEW-CLIP' ) );
		} finally {
			$leases->release( $other );
		}

		$this->assertStringContainsString( 'The decisions are saved.', $create() );
		wp_cache_flush();
		$id = wc_get_product_id_by_sku( 'NEW-CLIP' );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( $id, $this->importer->states( array( 850 ) )[850]->record->mapping[ $group ][1]->product_id );
	}

	/** @param bool|null $is_new Null when either is right. */
	private function assert_owner( ?bool $is_new ): void {
		wp_cache_flush();
		$is_published = DefinitionStatus::Published === DefinitionStore::open()->find( DocumentBuilder::key( 850 ) )?->status;
		$is_new     ??= $is_published;

		$this->assertSame( $is_new, $is_published );
		$this->assertSame( $is_new ? array( null, $this->original ) : array( $this->original, null ), array( ImportStore::raw( 850, ImportStore::LEGACY ), ImportStore::raw( 850, Records::BACKUP ) ) );
	}

	private function status_of_host(): string {
		wp_cache_flush();

		return $this->importer->states( array( 850 ) )[850]->status();
	}

	/** Whether the page of the product offers the options of the definition. */
	private function is_offered(): bool {
		return str_contains( $this->shopper()->get( $this->path() )->body, 'Loose' );
	}

	private function path(): string {
		return (string) wp_parse_url( (string) get_permalink( 850 ), PHP_URL_PATH );
	}

	private function add_with_dropdown( Shopper $shopper ): void {
		$shopper->post(
			$this->path(),
			array(
				'add-to-cart'             => 850,
				'quantity'                => 1,
				'addon-90000000000000027' => 1,
			)
		);
	}

	private function add_with_definition( Shopper $shopper ): void {
		$selection = ImportStore::selection( 850, 1, 1 );
		$quote     = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $selection . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0]->json();
		$response  = $shopper->store(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'               => 'add',
					'requestId'        => 'request-first',
					'selection'        => $selection,
					'quoteFingerprint' => $quote['quoteFingerprint'],
				),
			)
		);
		$this->assertSame( 200, $response->status );
	}

	/** @return list<int> */
	private function prices( Shopper $shopper ): array {
		return array_map( static fn( array $item ): int => (int) $item['prices']['price'], $shopper->store( 'GET', 'cart' )->json()['items'] );
	}

	/** What WooCommerce charges for all rows, whatever each of them shows. */
	private function total( Shopper $shopper ): int {
		return (int) $shopper->store( 'GET', 'cart' )->json()['totals']['total_items'];
	}

	/** @return list<string> Of every order. */
	private function subtotals(): array {
		return array_map( static fn( \WC_Order $order ): string => wc_format_decimal( $order->get_subtotal(), 2 ), $this->placed_orders() );
	}

	private function checkout( Shopper $shopper ): Response {
		$address = array(
			'first_name' => 'Alex',
			'last_name'  => 'Example',
			'address_1'  => '100 Example Street',
			'city'       => 'Springfield',
			'state'      => 'IL',
			'postcode'   => '62701',
			'country'    => 'US',
		);

		return $shopper->store(
			'POST',
			'checkout',
			array(
				'billing_address'  => $address + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => $address,
				'payment_method'   => 'cod',
			)
		);
	}
}
