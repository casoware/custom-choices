<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use LogicException;
use wpdb;

/**
 * One database transaction around a test.
 *
 * Transactions of the code under test become savepoints, so that its rollbacks still work and its commits
 * stay inside. Statements that would end the transaction are refused.
 */
final class Transaction {
	private const MARKER = 'cwchoice_test_transaction';

	/** Statements that commit implicitly in MariaDB. Those on temporary tables do not. */
	private const COMMITS = '/^(?:(?:CREATE|DROP)\s+(?!TEMPORARY\b)|ALTER|RENAME|TRUNCATE|LOCK|UNLOCK|ANALYZE|CHECK|OPTIMIZE|REPAIR|FLUSH|GRANT|REVOKE|INSTALL|UNINSTALL|RESET|SET\s+PASSWORD)\b/i';

	/** Whether the code under test has a transaction open. */
	private bool $open = false;

	private ?string $refused = null;

	private function __construct( private readonly wpdb $database ) {}

	public static function begin(): self {
		$transaction = new self( $GLOBALS['wpdb'] );
		$transaction->database->query( 'START TRANSACTION' );

		// This row must be gone after the rollback; otherwise something committed behind the filter.
		$transaction->database->insert(
			$transaction->database->options,
			array(
				'option_name'  => self::MARKER,
				'option_value' => '1',
				'autoload'     => 'off',
			)
		);
		add_filter( 'query', array( $transaction, 'rewrite' ), PHP_INT_MAX );

		return $transaction;
	}

	/**
	 * @return string|null Why the rollback could not undo everything.
	 */
	public function roll_back(): ?string {
		remove_filter( 'query', array( $this, 'rewrite' ), PHP_INT_MAX );
		$this->database->query( 'ROLLBACK' );
		$this->database->query( 'DO RELEASE_ALL_LOCKS()' );

		$left = $this->database->query( $this->database->prepare( 'DELETE FROM %i WHERE option_name = %s', $this->database->options, self::MARKER ) );

		if ( null !== $this->refused ) {
			return $this->refused;
		}

		return 0 === $left ? null : 'The transaction of this test was committed, so the store had to be restored.';
	}

	public function rewrite( string $query ): string {
		$statement = trim( (string) preg_replace( '#^(?:\s+|/\*.*?\*/|--[^\n]*\n)+#s', '', $query ), " \t\n\r;" );

		if ( preg_match( self::COMMITS, $statement ) ) {
			$this->refused = "This statement would commit the transaction of the test: $statement. Set TRANSACTION to false in the test class.";
			throw new LogicException( $this->refused );
		}

		if ( preg_match( '/^(?:START\s+TRANSACTION|BEGIN)\b/i', $statement ) ) {
			// Setting a savepoint again replaces it, as a second start commits the first transaction.
			$this->open = true;
			return 'SAVEPOINT ' . self::MARKER;
		}

		if ( preg_match( '/^(COMMIT|ROLLBACK)(?!\s+TO\b)/i', $statement, $end ) ) {
			$was_open   = $this->open;
			$this->open = false;

			if ( ! $was_open ) {
				return 'DO 0';
			}

			return ( 'COMMIT' === strtoupper( $end[1] ) ? 'RELEASE SAVEPOINT ' : 'ROLLBACK TO SAVEPOINT ' ) . self::MARKER;
		}

		return preg_match( '/^SET\s+(?:SESSION\s+|@@)?autocommit\b/i', $statement ) ? 'DO 0' : $query;
	}
}
