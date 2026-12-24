<?php
// phpcs:disable WordPress.DB.RestrictedFunctions, WordPress.DB.RestrictedClasses -- It runs without WordPress.
/**
 * Puts the database back to the snapshot and empties the object cache and the recorded files.
 *
 * It needs no WordPress, so the command line, a running test and the control route of the test store
 * can all include it.
 */

declare( strict_types=1 );

( static function (): void {
	$folder = '/var/www/html/wp-content/cwchoice-test';

	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	$database = new mysqli(
		(string) getenv( 'WORDPRESS_DB_HOST' ),
		(string) getenv( 'WORDPRESS_DB_USER' ),
		(string) getenv( 'WORDPRESS_DB_PASSWORD' ),
		(string) getenv( 'WORDPRESS_DB_NAME' )
	);

	// Everything goes, tables that a test created included.
	$tables = array_column( $database->query( 'SHOW TABLES' )->fetch_all(), 0 );
	$script = 'SET FOREIGN_KEY_CHECKS = 0;';

	if ( array() !== $tables ) {
		$script .= 'DROP TABLE `' . implode( '`, `', $tables ) . '`;';
	}

	$database->multi_query( $script . file_get_contents( "$folder/snapshot.sql" ) );

	while ( $database->more_results() ) {
		$database->next_result();
	}

	$database->close();

	// WordPress works without exceptions, and this setting holds for the whole process.
	mysqli_report( MYSQLI_REPORT_OFF );

	if ( '' !== (string) getenv( 'CWCHOICE_CACHE' ) ) {
		$redis = stream_socket_client( 'tcp://redis:6379', $code, $message, 5 );

		if ( false === $redis ) {
			throw new RuntimeException( "The object cache does not answer: $message" );
		}

		fwrite( $redis, "FLUSHALL\r\n" );
		fgets( $redis );
		fclose( $redis );
	}

	array_map( unlink( ... ), array_merge( (array) glob( "$folder/*.jsonl" ), (array) glob( "$folder/*.log" ), (array) glob( "$folder/dirty" ) ) );
} )();
