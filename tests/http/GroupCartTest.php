<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Selections;

/** One cart and several requests: every worker loads the session in a process of its own. */
final class GroupCartTest extends HttpTestCase {
	private const ROUNDS = 8;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'lamp@1' );
	}

	public function test_of_two_parallel_replaces_with_the_same_version_one_wins(): void {
		$group = Worker::run( 'add_group', array( 'customer', 'request-first', Selections::cable() ) );

		for ( $version = 1; $version <= self::ROUNDS; $version++ ) {
			$results = Worker::together(
				array_map(
					static fn( string $label ): Worker => new Worker( 'replace_group', array( 'customer', $group, $version, Selections::cable( 2, array( 'label' => $label ) ) ) ),
					array( "ONE $version", "TWO $version" )
				)
			);
			$winner  = array( "ONE $version", "TWO $version" )[ (int) array_search( 'done', $results, true ) ];
			sort( $results );
			$this->assertSame( array( 'cart_conflict', 'done' ), $results );

			$cart = Worker::run( 'read_cart', array( 'customer' ) );
			$this->assertSame( array( $group ), array_keys( $cart['groups'] ) );
			$this->assertSame( array( $version + 1, 'ok', $winner ), array( $cart['groups'][ $group ]['version'], $cart['groups'][ $group ]['state'], $cart['groups'][ $group ]['answers']['label'] ) );
			$this->assertSame( array( 7600, 1800, 600, 500, 1620 ), array_column( $cart['rows'][ $group ], 3 ) );
		}
	}

	/** The same submission arrives several times at once, as after a double click or a lost response. */
	public function test_parallel_replays_give_one_group(): void {
		$groups = Worker::together( array_map( static fn(): Worker => new Worker( 'add_group', array( 'manager', 'request-double', Selections::lamp() ) ), range( 1, 3 ) ) );

		$this->assertCount( 1, array_unique( $groups ) );
		$this->assertCount( 1, Worker::run( 'read_cart', array( 'manager' ) )['groups'] );
	}

	public function test_a_process_that_dies_before_the_write_leaves_the_old_cart(): void {
		$first = Worker::run( 'add_group', array( 'admin', 'request-first', Selections::lamp() ) );
		$this->assertNull( Worker::run( 'add_group_and_die', array( 'admin', 'request-second', Selections::cable() ) ) );
		$this->assertSame( array( $first ), array_keys( Worker::run( 'read_cart', array( 'admin' ) )['rows'] ) );

		// The lease of the dead process ends after ten seconds.
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET expires_at = '2020-01-01'", Database::table( 'locks' ) ) );
		$second = Worker::run( 'add_group', array( 'admin', 'request-second', Selections::cable() ) );
		$cart   = Worker::run( 'read_cart', array( 'admin' ) );
		$this->assertSame( array( $first, $second ), array_keys( $cart['rows'] ) );
		$this->assertCount( 5, $cart['rows'][ $second ] );
	}
}
