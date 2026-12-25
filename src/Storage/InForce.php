<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\InvalidInput;

/**
 * Which definitions are in force and for which hosts, written down a second time outside the tables of this plugin.
 * When those cannot be read, or come back empty, this still tells the products that must not be sold without their
 * choices from all others.
 *
 * It also has the paused and trashed definitions whose products would lack a part: an entry that is there although its
 * definition is not published keeps those products from being sold. See References::hold().
 *
 * Each definition has an option of its own that is not loaded with every page. It changes in the transaction that
 * starts or ends the definition, so two people who publish at the same time do not wait for each other. It is written
 * and read past the caches, which would keep what a transaction has taken back.
 */
final readonly class InForce {
	/** The MD5 of the key follows. */
	public const PREFIX = 'cwchoice_in_force_';

	public function __construct( private Database $database ) {}

	/**
	 * Everything that was in force.
	 *
	 * @return array<string, Scope> By the key of the definition, sorted.
	 */
	public function all(): array {
		$found = array();

		foreach ( $this->database->rows( 'SELECT option_value AS scope FROM %i WHERE option_name LIKE %s', Database::store_table( 'options' ), self::pattern() ) as $row ) {
			$scope = self::read( (string) $row['scope'] );

			if ( null !== $scope ) {
				$found[ $scope->id ] = $scope;
			}
		}

		ksort( $found, SORT_STRING );

		return $found;
	}

	public function of( string $key ): ?Scope {
		return self::read( (string) $this->database->value( 'SELECT option_value FROM %i WHERE option_name = %s', Database::store_table( 'options' ), self::name( $key ) ) );
	}

	/**
	 * @param non-empty-list<Scope> $scopes Of one definition. More than one when nobody knows which of them is right.
	 */
	public function write( array $scopes ): void {
		$scope = $scopes[0];

		if ( count( $scopes ) > 1 ) {
			$scope = new Scope( $scope->id, $scope->revision, 0, array_merge( ...array_map( static fn( Scope $known ): array => $known->include, $scopes ) ), array(), null );
		}

		$this->database->run(
			"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
			Database::store_table( 'options' ),
			self::name( $scope->id ),
			$scope->to_json()
		);
	}

	public function delete( string $key ): void {
		$this->database->run( 'DELETE FROM %i WHERE option_name = %s', Database::store_table( 'options' ), self::name( $key ) );
	}

	public function delete_all(): void {
		$this->database->run( 'DELETE FROM %i WHERE option_name LIKE %s', Database::store_table( 'options' ), self::pattern() );
	}

	/** Keys differ in upper and lower case, names of options do not. */
	private static function name( string $key ): string {
		return self::PREFIX . md5( $key );
	}

	private static function pattern(): string {
		return addcslashes( self::PREFIX, '_' ) . '%';
	}

	private static function read( string $json ): ?Scope {
		try {
			return '' === $json ? null : Scope::from_json( $json );
		} catch ( InvalidInput ) {
			return null;
		}
	}
}
