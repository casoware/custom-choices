<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\Transaction;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Without this isolation the results of all other integration tests would depend on their order. */
#[Group( 'smoke' )]
final class TransactionTest extends TestCase {
	private Transaction $transaction;

	protected function setUp(): void {
		wp_cache_flush();
		$this->transaction = Transaction::begin();
	}

	protected function tearDown(): void {
		$this->transaction->roll_back();
		$GLOBALS['wpdb']->query( 'DROP TABLE IF EXISTS cwchoice_test_table' );
		wp_cache_flush();
	}

	public function test_transactions_inside_a_test_work_and_leave_nothing(): void {
		wc_transaction_query( 'start' );
		update_option( 'cwchoice_test_a', '1' );
		wc_transaction_query( 'commit' );

		wc_transaction_query( 'start' );
		update_option( 'cwchoice_test_b', '1' );
		wc_transaction_query( 'rollback' );
		wc_transaction_query( 'commit' );

		wp_cache_flush();
		$this->assertSame( '1', get_option( 'cwchoice_test_a' ) );
		$this->assertFalse( get_option( 'cwchoice_test_b' ) );

		$this->assertNull( $this->transaction->roll_back() );

		wp_cache_flush();
		$this->assertFalse( get_option( 'cwchoice_test_a' ) );
	}

	public function test_a_statement_that_would_commit_is_refused(): void {
		$GLOBALS['wpdb']->query( 'CREATE TEMPORARY TABLE cwchoice_test_table (id INT)' );
		$GLOBALS['wpdb']->query( 'DROP TEMPORARY TABLE cwchoice_test_table' );

		try {
			$GLOBALS['wpdb']->query( "/* install */\n\tCREATE TABLE cwchoice_test_table (id INT)" );
			$this->fail( 'The statement was accepted.' );
		} catch ( LogicException $refused ) {
			$this->assertSame( $refused->getMessage(), $this->transaction->roll_back() );
		}
	}

	public function test_a_commit_behind_the_filter_is_noticed(): void {
		// phpcs:ignore WordPress.DB.RestrictedFunctions -- Exactly what the marker row has to catch.
		mysqli_query( $GLOBALS['wpdb']->dbh, 'CREATE TABLE cwchoice_test_table (id INT)' );

		$this->assertStringContainsString( 'was committed', (string) $this->transaction->roll_back() );
	}
}
