<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Request;
use Casoware\CustomChoices\Storage\Requests;
use Casoware\CustomChoices\Storage\RequestState;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

final class RequestsTest extends StoreTestCase {
	private const ID = '5e0c1f1e-3f0e-4c55-9d0a-0e6a3a1f2b01';

	private Requests $requests;

	private string $session;

	private string $group;

	protected function setUp(): void {
		parent::setUp();
		$this->requests = new Requests( DefinitionStore::database() );
		$this->session  = Requests::session_hash( 't_guest' );
		$this->group    = wp_generate_uuid4();
		$this->fix_clock( '2026-05-01 10:00:00' );
	}

	public function test_a_replay_gets_the_result_of_the_first_attempt(): void {
		$first = $this->begin();
		$this->assertEquals( new Request( $this->session, self::ID, $this->group, RequestState::Pending, false ), $first );

		$interrupted = $this->begin( group: wp_generate_uuid4() );
		$this->assertEquals( new Request( $this->session, self::ID, $this->group, RequestState::Pending, true ), $interrupted );

		$this->requests->done( $interrupted );
		$this->assertEquals( new Request( $this->session, self::ID, $this->group, RequestState::Done, false ), $this->begin( group: wp_generate_uuid4() ) );

		$this->requests->group_removed( Requests::session_hash( 't_other' ), $this->group );
		$this->assertSame( RequestState::Done, $this->begin()->state );
		$this->requests->group_removed( $this->session, $this->group );
		$this->assertSame( RequestState::Removed, $this->begin()->state );
	}

	public function test_a_failed_request_can_be_tried_again(): void {
		$this->requests->failed( $this->begin() );
		$this->assertEquals( new Request( $this->session, self::ID, $this->group, RequestState::Pending, false ), $this->begin() );
		$this->assertTrue( $this->begin()->is_interrupted );
	}

	/** The attempt that failed can be older than the one that worked, when its lease had expired. */
	public function test_a_late_failure_does_not_undo_what_is_done(): void {
		$slow = $this->begin();
		$this->requests->done( $this->begin() );
		$this->requests->failed( $slow );
		$this->assertSame( RequestState::Done, $this->begin()->state );
	}

	/** Also when the attempt died before it could say that it was done. */
	public function test_a_group_that_was_removed_does_not_come_back(): void {
		$this->begin();
		$this->requests->group_removed( $this->session, $this->group );
		$this->assertSame( RequestState::Removed, $this->begin()->state );
	}

	public function test_requests_follow_the_cart_to_the_customer(): void {
		$guest    = $this->session;
		$customer = Requests::session_hash( '7' );
		$open     = $this->begin();
		Definitions::note_publication();

		// The customer has used the same ID before. Their own request stays as it is.
		$this->session = $customer;
		$this->requests->done( $this->begin( 'other input' ) );
		$this->requests->begin( $guest, 'another-request', hash( 'sha256', 'input' ), $this->group );
		do_action( 'woocommerce_guest_session_to_user_id', 't_guest', '7' );

		$this->assertSame( RequestState::Done, $this->begin( 'other input' )->state );
		$this->assertTrue( $this->requests->begin( $customer, 'another-request', hash( 'sha256', 'input' ), $this->group )->is_interrupted );

		// The attempt that the login overtook writes nothing: its cart is gone.
		$this->requests->move( $guest, Requests::session_hash( '8' ) );
		$this->expectException( Refused::class );
		$this->expectExceptionMessage( IssueCode::CartConflict->value );
		$this->requests->done( $open );
	}

	public function test_another_input_under_the_same_id_is_a_conflict(): void {
		$request = $this->begin();

		foreach ( array( 'done', 'failed' ) as $state ) {
			$this->requests->$state( $request );

			try {
				$this->begin( 'other input' );
				$this->fail( 'The conflict was not noticed.' );
			} catch ( Refused $refused ) {
				$this->assertSame( IssueCode::RequestConflict, $refused->error );
			}
		}

		// Another session may use the same ID.
		$this->session = Requests::session_hash( '1' );
		$this->assertFalse( $this->begin( 'other input' )->is_interrupted );
	}

	public function test_a_request_id_that_does_not_fit_is_refused(): void {
		$this->expectException( InvalidInput::class );
		$this->requests->begin( $this->session, str_repeat( 'a', 65 ), hash( 'sha256', '' ), $this->group );
	}

	public function test_requests_and_leases_go_after_they_expire(): void {
		$leases = new Leases();
		$count  = static fn(): array => array( DefinitionStore::database()->value( 'SELECT COUNT(*) FROM %i', Database::table( 'requests' ) ), $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Database::table( 'locks' ) ) );
		$this->requests->done( $this->begin() );
		$leases->acquire( 'cleanup-test', 10 );

		$this->fix_clock( '2026-05-08 10:00:00' );
		do_action( 'cwchoice_cleanup' );
		$this->assertSame( RequestState::Done, $this->begin()->state, 'Seven days are not over.' );

		$this->fix_clock( '2026-05-08 10:00:01' );
		$this->assertFalse( $this->begin( 'other input' )->is_interrupted, 'An expired row does not count, also before the job ran.' );

		$this->fix_clock( '2026-06-01 10:00:00' );
		do_action( 'cwchoice_cleanup' );
		$this->assertSame( array( '0', '0' ), $count() );
	}

	private function begin( string $input = 'input', ?string $group = null ): Request {
		return $this->requests->begin( $this->session, self::ID, hash( 'sha256', $input ), $group ?? $this->group );
	}
}
