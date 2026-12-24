<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\DocumentBuilder;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\NotAllowed;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Approving a plan and storing its definitions, which no shopper notices. */
#[Group( 'Q13' )]
final class ImportApplyTest extends StoreTestCase {
	private const FIELD = '90000000000000027';

	private Importer $importer;

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
		$legacy = Vectors::get( 'V21' )->legacy;
		ImportStore::put_all( $legacy );
		$this->importer = ImportStore::review( $legacy );
	}

	public function test_the_definition_is_a_draft_for_no_product_and_the_record_says_who_and_when(): void {
		$this->fix_clock( '2030-05-06 07:08:09 UTC' );
		$this->approve( 800 );
		$this->assertSame( HostState::APPROVED, $this->status_of( 800 ) );
		$this->assertSame( array( 800 ), $this->importer->apply() );
		$this->assertSame( HostState::APPLIED, $this->status_of( 800 ) );

		$stored = DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );
		$this->assertSame( array( DefinitionStatus::Draft, null, 'Options of Demo Lamp' ), array( $stored->status, $stored->published_revision, $stored->title ) );
		$this->assertSame( array(), json_decode( $stored->draft )->targets->include );

		$last = array_slice( $this->importer->states( array( 800 ) )[800]->record->history, -1 )[0];
		$this->assertSame(
			array(
				'at'    => '2030-05-06T07:08:09Z',
				'by'    => get_current_user_id(),
				'event' => 'applied',
			),
			$last
		);

		// Somebody publishes the draft by hand: still nobody pays twice, because it is for no product.
		DefinitionStore::open()->publish( $stored->key, $stored->lock_version, null );
		$this->assertSame( array( false ), LiveCart::quotes()->need_configuration( array( array( 800, null ) ) ) );
	}

	public function test_a_second_apply_changes_nothing(): void {
		$this->approve( 800, 850 );
		$this->assertSame( array( 800, 850 ), $this->importer->apply() );
		$before = self::contents();

		$this->assertSame( array(), $this->importer->apply() );
		$this->assertSame( array(), $this->importer->apply( array( 850 ) ) );
		$this->assertSame( $before, self::contents() );
	}

	/**
	 * @return array<string, array{Closure(): mixed, string, string}> What happens after the approval, code and reason.
	 */
	public static function changes(): array {
		$row = Vectors::get( 'V21' )->legacy['groups'][0];

		return array(
			'another price'           => array( static fn() => ImportStore::put( 800, array( ImportStore::group( array( 'options' => array( array( 'Base', '', 1 ), array( 'Loose', '5.00', 1 ), array( 'Old', '8.00', 0 ) ) ) + $row ) ) ), 'source_changed', 'changed_since_approval' ),
			'the same, stored anew'   => array( static fn() => ImportStore::put( 800, (string) wp_json_encode( array( ImportStore::group( $row ) ) ) ), 'source_changed', 'changed_since_approval' ),
			'the dropdowns are gone'  => array( static fn() => delete_post_meta( 800, ImportStore::LEGACY ), 'source_changed', 'changed_since_approval' ),
			'another tax class'       => array( static fn() => self::save( 810, static fn( $product ) => $product->set_tax_class( 'reduced-rate' ) ), 'source_changed', 'changed_since_approval' ),
			'another SKU of the part' => array( static fn() => self::save( 810, static fn( $product ) => $product->set_sku( 'DEMO-OTHER' ) ), 'source_changed', 'changed_since_approval' ),
			'hidden in the shop'      => array( static fn() => self::save( 800, static fn( $product ) => $product->set_catalog_visibility( 'hidden' ) ), 'source_changed', 'changed_since_approval' ),
			'another currency'        => array( static fn() => update_option( 'woocommerce_currency', 'EUR' ), 'source_changed', 'changed_since_approval' ),
			'another scope'           => array( static fn() => ImportStore::open()->declare_scope( 'unknown' ), 'source_changed', 'changed_since_approval' ),
			'other decisions'         => array( static fn() => ImportStore::open()->decide( 800, array( '90000000000000027' => array( Decision::answer( 'Base' ), Decision::part( 'Loose', 810, null, 'installed' ) ) ) ), 'stale_revision', 'not_approved' ),
			'a definition of this ID' => array( static fn() => DefinitionStore::open()->create( 'Mine', '{"id":"' . DocumentBuilder::key( 800 ) . '"}' ), 'stale_revision', 'definition_changed' ),
		);
	}

	#[DataProvider( 'changes' )]
	public function test_an_approval_is_for_what_was_seen( Closure $change, string $code, string $reason ): void {
		$this->approve( 800, 850 );
		$change();
		$before = self::contents();

		$this->refused( fn() => $this->importer->apply( array( 800, 850 ) ), $code, $reason );
		$this->assertSame( $before, self::contents(), 'The other product waits as well.' );
	}

	public function test_what_changed_while_somebody_read_the_plan_is_not_approved(): void {
		$seen = array_column( $this->importer->plan()->hosts, 'digest', 'id' );
		self::save( 810, static fn( $product ) => $product->set_sku( 'DEMO-OTHER' ) );
		$this->refused( fn() => $this->importer->approve( $seen ), 'source_changed', 'changed_since_seen' );
		$this->assertSame( array( HostState::OPEN, HostState::OPEN ), array( $this->status_of( 800 ), $this->status_of( 850 ) ) );
	}

	public function test_a_new_approval_changes_the_same_definition(): void {
		$this->approve( 800 );
		$this->importer->apply();
		$first = DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );

		$this->importer->decide( 800, array( self::FIELD => array( Decision::answer( 'Base' ), Decision::part( 'Loose', 810, null, 'installed' ) ) ) );
		$this->assertSame( HostState::OPEN, $this->status_of( 800 ) );
		$this->approve( 800 );
		$this->assertSame( array( 800 ), $this->importer->apply() );

		$second = DefinitionStore::open()->find( DocumentBuilder::key( 800 ) );
		$this->assertSame( $first->id, $second->id );
		$this->assertStringContainsString( '"fulfillment":"installed"', $second->draft );
	}

	public function test_prices_that_were_not_compared_need_a_word(): void {
		$options = array_map( static fn( int $index ): array => array( "Size $index", '0', 1 ), range( 0, 14 ) );
		$group   = ImportStore::group( array( 'options' => $options ) + Vectors::get( 'V21' )->legacy['groups'][1] );
		$map     = array_map( static fn( array $option ): Decision => Decision::answer( $option[0] ), $options );
		ImportStore::put( 850, array( $group, array( 'id' => '2' ) + $group, array( 'id' => '3' ) + $group ) );
		$this->importer->decide( 850, array_fill_keys( array( self::FIELD, '2', '3' ), $map ) );
		$digest = $this->importer->plan( array( 850 ) )->host( 850 )->digest;

		$this->refused( fn() => $this->importer->approve( array( 850 => $digest ) ), 'limit_exceeded', 'incomplete' );
		$this->importer->approve( array( 850 => $digest ), true );
		$this->assertSame( HostState::APPROVED, $this->status_of( 850 ) );
	}

	public function test_only_who_may_manage_choices_and_edit_the_product_can_do_anything(): void {
		$digest = $this->importer->plan()->host( 800 )->digest;
		$ways   = array(
			fn() => $this->importer->use_store(),
			fn() => $this->importer->use_file( 'a.csv', '' ),
			fn() => $this->importer->declare_scope( 'supplied' ),
			fn() => $this->importer->decide( 800, array() ),
			fn() => $this->importer->approve( array( 800 => $digest ) ),
			fn() => $this->importer->apply( array( 800 ) ),
			fn() => $this->importer->activate( 800 ),
			fn() => $this->importer->roll_back( 800 ),
		);
		$before = self::contents();

		foreach ( array( null, 'customer', 'manager' ) as $login ) {
			$this->act_as( $login );
			add_filter( 'user_has_cap', static fn( array $caps ): array => array_diff_key( $caps, 'manager' === $login ? array( 'cwchoice_manage' => true ) : array() ) );
			$before = self::contents();

			foreach ( $ways as $at => $way ) {
				try {
					$way();
					$this->fail( "$login was allowed to do $at." );
				} catch ( NotAllowed ) {
					$this->assertSame( $before, self::contents() );
				}
			}

			remove_all_filters( 'user_has_cap' );
		}

		// The capability of the plugin alone is not enough to change a product.
		add_filter( 'user_has_cap', static fn(): array => array( 'cwchoice_manage' => true ) );
		$this->expectException( NotAllowed::class );
		$this->importer->decide( 800, array() );
	}

	private function approve( int ...$ids ): void {
		$this->importer->approve( array_intersect_key( array_column( $this->importer->plan()->hosts, 'digest', 'id' ), array_flip( $ids ) ) );
	}

	private function status_of( int $id ): string {
		return $this->importer->states( array( $id ) )[ $id ]->status();
	}

	private function refused( Closure $work, string $code, string $reason ): void {
		try {
			$work();
			$this->fail( 'It was not refused.' );
		} catch ( ImportRefused $refused ) {
			$this->assertSame( array( $code, $reason ), array( $refused->problems[0]->error->value, $refused->problems[0]->reason ) );
		}
	}

	private static function save( int $id, Closure $change ): void {
		$product = wc_get_product( $id );
		$change( $product );
		$product->save();
	}

	private static function contents(): string {
		$tables = array( 'postmeta', 'cwchoice_definitions', 'cwchoice_revisions', 'cwchoice_refs' );
		$rows   = array_map( static fn( string $table ): mixed => $GLOBALS['wpdb']->get_results( "SELECT * FROM {$GLOBALS['wpdb']->prefix}$table ORDER BY 1, 2" ), $tables );

		return hash( 'sha256', (string) wp_json_encode( array( $rows, get_option( 'cwchoice_import' ) ) ) );
	}
}
