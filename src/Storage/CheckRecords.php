<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;

/**
 * What a check that takes several requests has found so far. Only the server writes it, and nobody needs it for long.
 *
 * Each one is an option that is not loaded with every page. A transient could live in a cache that forgets it, and the
 * check would then begin again and again.
 */
final readonly class CheckRecords {
	private const PREFIX = 'cwchoice_check_';

	private const MINUTES = 15;

	public function __construct( private Database $database ) {}

	/**
	 * @param string $key SHA-256 of everything that the check depends on.
	 * @return array{data: array<string, mixed>, age: int}|null With the seconds since it was stored. Null when there is none any more.
	 */
	public function load( string $key ): ?array {
		$record = json_decode( (string) get_option( self::PREFIX . $key, '' ), true );
		$age    = Clock::now()->getTimestamp() - (int) ( $record['stored'] ?? 0 );

		if ( ! is_array( $record['data'] ?? null ) || $age > self::MINUTES * MINUTE_IN_SECONDS ) {
			return null;
		}

		return array(
			'data' => $record['data'],
			'age'  => $age,
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function save( string $key, array $data ): void {
		$record = array(
			'stored' => Clock::now()->getTimestamp(),
			'data'   => $data,
		);

		update_option( self::PREFIX . $key, (string) wp_json_encode( $record ), false );
	}

	public function delete( string $key ): void {
		delete_option( self::PREFIX . $key );
	}

	/** Remove what nobody went on with. */
	public function delete_expired(): void {
		foreach ( $this->names() as $name ) {
			if ( null === $this->load( substr( $name, strlen( self::PREFIX ) ) ) ) {
				delete_option( $name );
			}
		}
	}

	public function delete_all(): void {
		array_map( delete_option( ... ), $this->names() );
	}

	/**
	 * @return list<string>
	 */
	private function names(): array {
		$rows = $this->database->rows( 'SELECT option_name AS name FROM %i WHERE option_name LIKE %s', Database::store_table( 'options' ), addcslashes( self::PREFIX, '_' ) . '%' );

		return array_map( strval( ... ), array_column( $rows, 'name' ) );
	}
}
