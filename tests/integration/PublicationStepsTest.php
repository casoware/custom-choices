<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\CheckProgress;
use Casoware\CustomChoices\Catalog\Operation;
use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\TargetsChange;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\ManyHosts;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Support\WaitingOwner;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * A definition for so many products that checking them takes several requests. Here each request is one step long: three
 * parts for 250 products, one comparison of all of them, and the publication.
 */
final class PublicationStepsTest extends StoreTestCase {
	private const HOSTS = 250;

	private const FIRST = ManyHosts::FIRST;

	private const LAST = self::FIRST + self::HOSTS - 1;

	/** What the caller is told until the definition is in force. */
	private const UNDISTURBED = array( 100, 200, 250, 250 );

	protected function setUp(): void {
		parent::setUp();
		ManyHosts::add( self::HOSTS, 0 );
		$this->act_as( 'manager' );
	}

	public function test_nothing_is_in_force_before_every_product_was_checked(): void {
		$stored = self::draft();

		foreach ( self::UNDISTURBED as $checked ) {
			$progress = self::step( Operation::publish( 'note', 1, null ) );
			$this->assertInstanceOf( CheckProgress::class, $progress );
			$this->assertSame( array( $checked, self::HOSTS, array(), array() ), array( $progress->checked, $progress->total, $progress->issues, $progress->problems ) );
			$this->assertEquals( $stored, self::stored() );
		}

		$published = self::step( Operation::publish( 'note', 1, null ) );
		$this->assertSame( array( DefinitionStatus::Published, 1 ), array( $published->status, $published->published_revision ) );
		$this->assertSame( array(), self::records(), 'Nothing is left over.' );

		// The same request again, as when the answer got lost.
		$this->assert_refused( IssueCode::StaleRevision, Operation::publish( 'note', 1, null ) );
	}

	public function test_a_rollback_and_the_end_of_a_pause_go_the_same_way(): void {
		self::draft();
		$first = self::finish( Operation::publish( 'note', 1, null ) );
		self::finish( Operation::publish( 'note', $first->lock_version, 1 ) );
		self::set( self::LAST, '_sku', '' );

		$rollback = Operation::rollback( 'note', 3, 2, 1 );
		$this->assertSame( array( self::LAST ), $this->problems( $rollback ) );
		self::set( self::LAST, '_sku', 'BACK' );
		$this->assertSame( self::UNDISTURBED, self::steps( $rollback ) );
		$this->assertSame( array( DefinitionStatus::Published, 3, 4 ), array( self::stored()->status, self::stored()->published_revision, self::stored()->lock_version ) );

		DefinitionStore::open()->pause( 'note', 4 );
		$resume = Operation::resume( 'note', 5 );
		self::set( self::LAST, '_sku', '' );
		$this->assertSame( array( self::LAST ), $this->problems( $resume ) );
		$this->assertSame( DefinitionStatus::Paused, self::stored()->status );
		self::set( self::LAST, '_sku', 'BACK' );
		$this->assertSame( self::UNDISTURBED, self::steps( $resume ) );
		$this->assertSame( array( DefinitionStatus::Published, 3 ), array( self::stored()->status, self::stored()->published_revision ) );
	}

	/** Whatever a finished check is bound to, somebody who has something else begins with the first product. */
	public function test_a_check_counts_only_for_what_it_was_made_for(): void {
		self::draft();
		self::finish( Operation::publish( 'note', 1, null ) );
		DefinitionStore::open()->publish( 'note', 2, 1 );
		$publish = Operation::publish( 'note', 3, 2 );
		$checked = static fn( Operation $operation ): int => self::step( $operation )->checked;
		array_map( static fn() => self::step( $publish ), self::UNDISTURBED );

		$this->assertSame( 100, $checked( Operation::rollback( 'note', 3, 2, 1 ) ), 'Another operation.' );
		wp_set_current_user( (int) username_exists( 'admin' ) );
		$this->assertSame( 100, $checked( $publish ), 'Another user.' );

		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->assert_refused( IssueCode::StaleRevision, Operation::publish( 'note', 3, 1 ) );
		$this->assert_refused( IssueCode::StaleRevision, Operation::publish( 'note', 2, 2 ) );
		$stored = self::stored();
		DefinitionStore::open()->save_draft( 'note', 3, $stored->title, self::document( array( 'preset' => 'guided' ) ) );
		$this->assert_refused( IssueCode::StaleRevision, $publish );
		$this->assertSame( 100, $checked( Operation::publish( 'note', 4, 2 ) ), 'Another draft.' );
		$this->assertSame( 2, self::stored()->published_revision );
	}

	public function test_an_old_check_is_forgotten(): void {
		$start = '2026-10-01T10:00:00Z';
		$this->fix_clock( $start );
		self::draft();
		$publish = Operation::publish( 'note', 1, null );
		array_map( static fn() => self::step( $publish ), self::UNDISTURBED );

		// For a while, the tab can still go on. It compares everything again before the end.
		$this->fix_clock( '2026-10-01T10:14:00Z' );
		$this->assertSame( 250, self::step( $publish )->checked );
		$this->fix_clock( '2026-10-01T10:30:00Z' );
		$this->assertSame( 100, self::step( $publish )->checked );

		$this->assertCount( 1, self::records() );
		do_action( Maintenance::CLEANUP );
		$this->assertCount( 1, self::records(), 'Somebody is at it.' );
		$this->fix_clock( '2026-10-01T10:46:00Z' );
		do_action( Maintenance::CLEANUP );
		$this->assertSame( array(), self::records() );
	}

	/**
	 * What can happen after a product was checked. The first one is in the first part, the last one is named by a target.
	 *
	 * @return array<string, array{Closure(): mixed, string}> And what the author is told.
	 */
	public static function changes(): array {
		$last = self::LAST;

		return array(
			'a SKU is gone'                        => array( static fn() => self::set( self::FIRST, '_sku', '' ), 'missing_sku ' . self::FIRST ),
			'two products have the same SKU'       => array( static fn() => $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->wc_product_meta_lookup, array( 'sku' => "HOST-$last" ), array( 'product_id' => self::FIRST ) ), 'missing_sku ' . self::FIRST ),
			'a price is gone'                      => array( static fn() => self::set( self::LAST, '_price', '' ), "missing_price $last" ),
			'a product is only for sale in others' => array( static fn() => self::set( self::LAST, '_cwchoice_sales_mode', 'component_only' ), "component_only $last" ),
			'a product is not public any more'     => array( static fn() => self::update( self::LAST, array( 'post_status' => 'draft' ) ), "product_unavailable $last" ),
			'a product is sold somewhere else'     => array( static fn() => wp_set_object_terms( self::LAST, 'external', 'product_type' ), "product_unavailable $last" ),
			'a product is deleted'                 => array( static fn() => self::update( self::LAST, array( 'post_type' => 'gone' ) ), "product_unavailable $last" ),
			'a product joins between others'       => array( static fn() => self::update( self::FIRST - 1, array( 'post_type' => 'product' ) ), 'missing_sku ' . ( self::FIRST - 1 ) ),
			'a product joins at the end'           => array( static fn() => self::update( self::LAST + 1, array( 'post_type' => 'product' ) ), 'missing_sku ' . ( self::LAST + 1 ) ),
			'another plugin charges for one'       => array( static fn() => ImportStore::put( self::FIRST, array( ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0] ) ) ), 'owner_conflict ' . self::FIRST ),
			'another definition for one product'       => array( static fn() => DefinitionStore::publish( 'cable@7', array( 'nodes' => array( self::field() ), 'rules' => array(), 'targets' => self::targets( array( 'productId' => self::FIRST ) ) ) ), 'id_collision cable/nodes/0/id' ), // phpcs:ignore -- Short.
			'a definition for other products'      => array( static fn() => DefinitionStore::publish( 'mat@1' ), '' ),
		);
	}

	/** @param Closure(): mixed $change */
	#[DataProvider( 'changes' )]
	public function test_a_change_after_the_check_is_noticed( Closure $change, string $expected ): void {
		self::spare_products();
		self::draft();
		$publish = Operation::publish( 'note', 1, null );

		foreach ( array( 100, 200, 250 ) as $checked ) {
			$this->assertSame( $checked, self::step( $publish )->checked );
		}

		$change();
		wp_cache_flush();

		if ( '' === $expected ) {
			$this->assertSame( DefinitionStatus::Published, self::finish( $publish )->status );
			return;
		}

		$told = self::told( $publish );
		$this->assertContains( $expected, $told, implode( ', ', $told ) );
		$this->assertSame( DefinitionStatus::Draft, self::stored()->status );
	}

	/** The later revisions would have no room. That is known before any product is looked at, however many there are. */
	public function test_a_first_revision_with_a_too_large_number_is_refused_at_once(): void {
		$document = self::document( array( 'revision' => 1000001 ) );
		$stored   = DefinitionStore::open()->create( 'Note', $document );
		self::set( self::FIRST, '_sku', '' );

		try {
			self::step( Operation::publish( 'note', 1, null ) );
			$this->fail( 'It was not refused.' );
		} catch ( InvalidInput $refused ) {
			$this->assertEquals( array( new Issue( IssueCode::LimitExceeded, 'revision' ) ), $refused->issues );
		}

		$found = self::publisher()->findings( $stored, $document );
		$this->assertEquals( array( array( new Issue( IssueCode::LimitExceeded, 'revision' ) ), array(), null ), array( $found->issues, $found->problems, $found->next ) );
		$this->assertSame( array(), self::records() );
	}

	/**
	 * Nobody can read what is in force, so the draft is about to replace it when somebody else gives the definition up.
	 */
	public function test_a_damaged_definition_can_go_to_the_trash_during_the_check(): void {
		self::draft();
		self::finish( Operation::publish( 'note', 1, null ) );
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET document = REPLACE( document, 'Note', 'Other' )", Database::table( 'revisions' ) ) );
		$lock = DefinitionStore::open()->pause( 'note', 2 )->lock_version;

		foreach ( array( 1, count( self::UNDISTURBED ) ) as $steps ) {
			$publish = Operation::publish( 'note', $lock, 1 );
			$this->assertSame( array_slice( self::UNDISTURBED, 0, $steps ), array_map( static fn(): int => self::step( $publish )->checked, range( 1, $steps ) ) );

			DefinitionStore::open()->trash( 'note', $lock );
			$this->assert_refused( IssueCode::StaleRevision, $publish );
			$this->assert_refused( IssueCode::StaleRevision, Operation::resume( 'note', $lock ) );
			$this->assert_refused( IssueCode::StaleRevision, Operation::rollback( 'note', $lock, 1, 1 ) );
			$this->assertSame( array( DefinitionStatus::Trashed, 1 ), array( self::stored()->status, self::stored()->published_revision ) );

			$lock = DefinitionStore::open()->restore( 'note', $lock + 1 )->lock_version;
		}

		// What was checked before does not count for the definition that is back.
		$this->assertSame( self::UNDISTURBED, self::steps( Operation::publish( 'note', $lock, 1 ) ) );
		$this->assertSame( array( DefinitionStatus::Published, 2 ), array( self::stored()->status, self::stored()->published_revision ) );
	}

	/**
	 * The hosts are the same as before, so nothing but the look at the definition's own products at the end can tell.
	 *
	 * @param list<string> $expected
	 */
	#[TestWith( array( 'shopper', array() ) )]
	#[TestWith( array( 'independent', array( 'component_only_detach 300' ) ) )]
	public function test_an_offered_product_that_is_only_a_part_since_the_check( string $link, array $expected ): void {
		$offer       = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes[3] );
		$offer->link = $link;
		DefinitionStore::open()->create( 'Note', self::document( array( 'nodes' => array( $offer ) ) ) );
		$publish = Operation::publish( 'note', 1, null );

		foreach ( array( 100, 200, 250 ) as $checked ) {
			$this->assertSame( $checked, self::step( $publish )->checked );
		}

		self::set( 300, '_cwchoice_sales_mode', 'component_only' );

		if ( array() === $expected ) {
			$this->assertSame( DefinitionStatus::Published, self::finish( $publish )->status );
		} else {
			$this->assertSame( $expected, self::told( $publish ) );
			$this->assertSame( DefinitionStatus::Draft, self::stored()->status );
		}
	}

	/** Another definition is published at the very last moment, after everything was compared. */
	public function test_two_definitions_that_do_not_fit_are_never_both_in_force(): void {
		self::draft();
		$is_done = false;
		$intrude = static function ( string $sql ) use ( &$is_done ): string {
			if ( ! $is_done && str_contains( $sql, 'FORCE INDEX (PRIMARY)' ) ) {
				$is_done = true;
				DefinitionStore::publish( 'cable@7', array( 'nodes' => array( self::field() ), 'rules' => array(), 'targets' => self::targets( array( 'productId' => self::FIRST ) ) ) ); // phpcs:ignore -- Short.
			}

			return $sql;
		};
		add_filter( 'query', $intrude );

		$this->assertContains( 'id_collision cable/nodes/0/id', self::told( Operation::publish( 'note', 1, null ) ) );
		$this->assertTrue( $is_done );
		$this->assertSame( DefinitionStatus::Draft, self::stored()->status );
	}

	/** Orders and price lists change products all the time. That is no reason to look at them again. */
	public function test_sales_do_not_hold_up_a_publication(): void {
		self::draft();
		$publish = Operation::publish( 'note', 1, null );
		$seen    = array();

		for ( $round = 1; $round < 20; $round++ ) {
			$progress = self::step( $publish );

			if ( ! $progress instanceof CheckProgress ) {
				break;
			}

			$seen[] = $progress->checked;

			foreach ( array( '_stock' => $round, 'total_sales' => $round, '_price' => 10 + $round, '_regular_price' => 10 + $round ) as $key => $value ) { // phpcs:ignore -- Short.
				self::set( self::FIRST + $round, $key, (string) $value );
				self::set( self::LAST - $round, $key, (string) $value );
			}
		}

		$this->assertSame( self::UNDISTURBED, $seen );
		$this->assertSame( DefinitionStatus::Published, self::stored()->status );
	}

	/** Even when something that matters changes before every single request, the check comes to its end. */
	public function test_a_store_that_never_rests_comes_to_an_end(): void {
		self::draft();
		$publish = Operation::publish( 'note', 1, null );
		$steps   = 0;

		do {
			self::set( self::FIRST + $steps, '_sku', "OTHER-$steps" );
			self::set( self::LAST - $steps, '_sku', "ANOTHER-$steps" );
			$result = self::step( $publish );
			++$steps;
		} while ( $result instanceof CheckProgress && $steps < 20 );

		// Three parts, the comparison, the two parts that have changed, and the end.
		$this->assertSame( 7, $steps );
		$this->assertSame( DefinitionStatus::Published, self::stored()->status );
	}

	/** Only what has changed is checked again, and what was repaired meanwhile is no problem any more. */
	public function test_a_problem_is_shown_early_and_can_be_repaired_meanwhile(): void {
		self::draft();
		self::set( self::FIRST, '_sku', '' );
		$publish = Operation::publish( 'note', 1, null );

		$this->assertSame( array( self::FIRST ), array_column( self::step( $publish )->problems, 'product_id' ) );
		self::step( $publish );
		self::set( self::FIRST, '_sku', 'REPAIRED' );
		$this->assertSame( array( self::FIRST ), array_column( self::step( $publish )->problems, 'product_id' ) );
		$this->assertSame( array(), self::step( $publish )->problems );
		$this->assertSame( DefinitionStatus::Published, self::finish( $publish )->status );
	}

	public function test_nobody_looks_further_after_a_hundred_problems(): void {
		self::draft();
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->postmeta} SET meta_value = '' WHERE meta_key = '_sku' AND post_id > %d", self::FIRST + 49 ) );
		wp_cache_flush();

		$this->assertCount( 50, self::step( Operation::publish( 'note', 1, null ) )->problems );
		$this->assertSame( range( self::FIRST + 50, self::FIRST + 149 ), $this->problems( Operation::publish( 'note', 1, null ) ) );
		$this->assertSame( array(), self::records() );
	}

	/** Two tabs ask in turns. */
	public function test_two_tabs_with_the_same_check_do_no_harm(): void {
		self::draft();
		$publish = Operation::publish( 'note', 1, null );
		$tabs    = array( self::publisher(), self::publisher() );
		$steps   = 0;

		do {
			$result = $tabs[ $steps % 2 ]->step( $publish );
			++$steps;
		} while ( $result instanceof CheckProgress );

		$this->assertSame( 5, $steps );
		$this->assert_refused( IssueCode::StaleRevision, $publish );
		$this->assertSame( array( 1, 2 ), array( self::stored()->published_revision, self::stored()->lock_version ) );
	}

	public function test_a_small_store_needs_one_request_and_leaves_no_trace(): void {
		self::draft( array( 'productId' => self::FIRST ) );
		$database = DefinitionStore::database();
		$writes   = array();
		add_filter(
			'query',
			static function ( string $sql ) use ( &$writes ): string {
				if ( 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b.*cwchoice_check_/is', $sql ) ) {
					$writes[] = $sql;
				}

				return $sql;
			}
		);
		$publisher = new Publisher( $database, DefinitionStore::open(), self::check() );

		$this->assertSame( DefinitionStatus::Published, $publisher->step( Operation::publish( 'note', 1, null ) )->status );
		$this->assertSame( array(), $writes );
	}

	/** Products with many variations fill a part sooner, so that it never takes too much time or memory. */
	public function test_a_part_has_no_more_than_so_many_variations(): void {
		ManyHosts::remove();
		ManyHosts::add( 4, 200 );
		$document = DefinitionStore::open()->upcoming( self::draft() );
		$change   = new TargetsChange( DefinitionStore::database(), 'note', $document );
		$after    = 0;
		$sizes    = array();

		do {
			$page    = $change->page( $after, 100 );
			$sizes[] = count( $page->hosts );
			$after   = $page->next;
		} while ( null !== $after );

		$this->assertSame( array( 2, 2 ), $sizes );
		$this->assertSame( DefinitionStatus::Published, self::finish( Operation::publish( 'note', 1, null ) )->status );
	}

	/** The published revision named a product that is gone. The draft does not, so it can be published. */
	public function test_only_the_new_targets_have_to_exist(): void {
		self::draft( array( 'productId' => self::LAST ) );
		self::finish( Operation::publish( 'note', 1, null ) );
		self::update( self::LAST, array( 'post_type' => 'gone' ) );
		DefinitionStore::open()->save_draft( 'note', 2, 'Note', self::document( array(), array( 'productId' => self::FIRST ) ) );

		$this->assertSame( 2, self::finish( Operation::publish( 'note', 3, 1 ) )->published_revision );
	}

	private static function step( Operation $operation ): StoredDefinition|CheckProgress {
		wp_cache_flush(); // As the next request finds it.

		return self::publisher()->step( $operation );
	}

	/** With no patience: a step is over after the first thing that it has done. */
	private static function publisher(): Publisher {
		return new Publisher( DefinitionStore::database(), DefinitionStore::open(), self::check(), 0.0 );
	}

	private static function check(): PublicationCheck {
		return new PublicationCheck( DefinitionStore::database(), new SnapshotBuilder( DefinitionStore::database() ), LiveCart::quotes(), new WaitingOwner() );
	}

	private static function finish( Operation $operation ): StoredDefinition {
		for ( $step = 0; $step < 20; $step++ ) {
			$result = self::step( $operation );

			if ( $result instanceof StoredDefinition ) {
				return $result;
			}
		}

		self::fail( 'It never comes to an end.' );
	}

	/**
	 * @return list<int> The products that were checked, in every answer before the end.
	 */
	private static function steps( Operation $operation ): array {
		$seen = array();

		do {
			$result = self::step( $operation );
			$seen[] = $result instanceof CheckProgress ? $result->checked : null;
		} while ( $result instanceof CheckProgress );

		return array_slice( $seen, 0, -1 );
	}

	/**
	 * @return list<string> Codes with the product or the path, of the refusal in the end.
	 */
	private static function told( Operation $operation ): array {
		$issue = static fn( Issue $issue ): string => "{$issue->error->value} $issue->path";

		try {
			self::finish( $operation );
		} catch ( UnfitProducts $refused ) {
			return array( ...array_map( static fn( ProductProblem $problem ): string => "{$problem->issue->error->value} $problem->product_id", $refused->problems ), ...array_map( $issue, $refused->issues ) );
		} catch ( InvalidInput $refused ) {
			return array_map( $issue, $refused->issues );
		}

		self::fail( 'It was published.' );
	}

	/**
	 * @return list<int> The products of the refusal in the end.
	 */
	private function problems( Operation $operation ): array {
		try {
			self::finish( $operation );
		} catch ( UnfitProducts $refused ) {
			return array_column( $refused->problems, 'product_id' );
		}

		self::fail( 'It was published.' );
	}

	private function assert_refused( IssueCode $code, Operation $operation ): void {
		try {
			self::step( $operation );
			$this->fail( 'It was not refused.' );
		} catch ( Refused $refused ) {
			$this->assertSame( $code, $refused->error );
		}
	}

	private static function stored(): StoredDefinition {
		return DefinitionStore::open()->find( 'note' ) ?? self::fail( 'There is none.' );
	}

	/**
	 * For the category, and for the last product by its name.
	 *
	 * @param array<string, mixed>|null $target Instead of these.
	 */
	private static function draft( ?array $target = null ): StoredDefinition {
		return DefinitionStore::open()->create( 'Note', self::document( array(), ...array_filter( array( $target ) ) ) );
	}

	/**
	 * @param array<string, mixed> $changes
	 * @param array<string, mixed> ...$targets
	 */
	private static function document( array $changes = array(), array ...$targets ): string {
		$targets = array() === $targets ? array( array( 'category' => ManyHosts::category() ), array( 'productId' => self::LAST ) ) : $targets;

		return DefinitionStore::fixture( 'cable@7', $changes + array( 'id' => 'note', 'revision' => null, 'nodes' => array( self::field() ), 'rules' => array(), 'targets' => self::targets( ...$targets ) ) ); // phpcs:ignore -- Short.
	}

	private static function field(): object {
		return (object) array(
			'id'    => 'note',
			'kind'  => 'field',
			'type'  => 'text',
			'label' => 'Note',
		);
	}

	/** @param array<string, mixed> ...$targets */
	private static function targets( array ...$targets ): object {
		return (object) array(
			'include' => array_map( static fn( array $target ): object => (object) $target, $targets ),
			'exclude' => array(),
		);
	}

	/** Products of the category without a SKU, before the others and behind them, that are none yet. */
	private static function spare_products(): void {
		foreach ( array( self::FIRST - 1, self::LAST + 1 ) as $id ) {
			$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "INSERT INTO {$GLOBALS['wpdb']->posts} (ID, post_type, post_title, post_status, post_excerpt, post_content, to_ping, pinged, post_content_filtered) VALUES (%d, 'spare', 'Spare', 'publish', '', '', '', '', '')", $id ) );
			self::set( $id, '_price', '3' );
			wp_set_object_terms( $id, array( ManyHosts::category() ), 'product_cat' );
		}
	}

	private static function set( int $id, string $key, string $value ): void {
		update_post_meta( $id, $key, $value );
	}

	/** @param array<string, string> $columns */
	private static function update( int $id, array $columns ): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, $columns, array( 'ID' => $id ) );
		wp_cache_flush();
	}

	/**
	 * @return list<string>
	 */
	private static function records(): array {
		return array_column( DefinitionStore::database()->rows( "SELECT option_name AS name FROM %i WHERE option_name LIKE 'cwchoice\_check\_%%'", Database::store_table( 'options' ) ), 'name' );
	}
}
