<?php
/**
 * Measures how long each request takes while a definition for many products is checked and published in a test store,
 * and removes the products again. It fails when a request takes longer than a proxy waits.
 *
 * Usage: bin/test-env run -- wp eval-file --use-include tests/perf/publish.php [products] [index of a shape] --user=admin
 *
 * It writes rows into the tables of the store. Only for a disposable store.
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- It fills and empties tables.

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Perf;

use Casoware\CustomChoices\Catalog\CheckProgress;
use Casoware\CustomChoices\Catalog\Operation;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\ManyHosts;
use WP_REST_Request;
use WP_REST_Response;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

/** Seconds that a request may take here. A proxy waits for 30, and other machines are slower. */
const LONGEST = 15.0;

function clean(): void {
	foreach ( array( 'scopes', 'refs', 'revisions', 'definitions' ) as $table ) {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DELETE FROM %i', Database::table( $table ) ) );
	}

	ManyHosts::remove();
}

function print_line( string $text ): void {
	fwrite( STDOUT, $text . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A terminal.
}

/**
 * Do something with nothing in the cache.
 *
 * @param callable(): mixed $work
 * @return array{mixed, float, int, float} Result, seconds, statements and megabytes.
 */
function measure( callable $work ): array {
	wp_cache_flush();
	wp_load_alloptions();
	gc_collect_cycles();
	memory_reset_peak_usage();

	$statements = $GLOBALS['wpdb']->num_queries;
	$start      = microtime( true );
	$result     = $work();

	return array( $result, microtime( true ) - $start, $GLOBALS['wpdb']->num_queries - $statements, memory_get_peak_usage() / MB_IN_BYTES );
}

/**
 * @param array<string, mixed> $body
 */
function ask( string $route, array $body ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', "/casoware-custom-choices/v1/definitions/cable/$route" );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( (string) wp_json_encode( $body ) );

	return rest_do_request( $request );
}

/**
 * Send requests until there is nothing more to ask, and say what they took.
 *
 * @param callable(mixed): (array<string, mixed>|null) $next The body after an answer, null after the last one.
 * @return float The longest one.
 */
function run( string $name, string $route, callable $next ): float {
	$taken  = array();
	$answer = null;
	$status = 0;
	$body   = $next( null );

	while ( null !== $body ) {
		$one     = measure( static fn(): WP_REST_Response => ask( $route, $body ) );
		$taken[] = $one;
		$status  = $one[0]->get_status();
		$answer  = json_decode( (string) wp_json_encode( $one[0]->get_data() ), true );
		$body    = $next( $answer );
	}

	if ( 200 !== $status ) {
		print_line( '  ' . substr( (string) wp_json_encode( $answer ), 0, 600 ) );
	}

	return report( "$name, status $status", $taken );
}

/**
 * @param non-empty-list<array{mixed, float, int, float}> $taken Of measure(), for each request.
 * @return float The longest one.
 */
function report( string $name, array $taken ): float {
	$times = array_column( $taken, 1 );
	print_line( sprintf( '  %-30s %3d requests, %6.1f s in all, longest %5.2f s, last %5.2f s, at most %4d statements and %3.0f MB', $name, count( $taken ), array_sum( $times ), max( $times ), end( $times ), max( array_column( $taken, 2 ) ), max( array_column( $taken, 3 ) ) ) );

	return max( $times );
}

/**
 * The parts of a definition as targets. It asks for something required, so it cannot be for its own parts as well.
 *
 * @return list<object>
 */
function parts( string $document ): array {
	preg_match_all( '/"productId":(\d+)/', $document, $found );

	return array_map( static fn( string $id ): object => (object) array( 'productId' => (int) $id ), array_values( array_unique( $found[1] ) ) );
}

/** Publish in steps that are ten times as short, as if the machine was that slow. */
function publish_in_steps( int $lock_version, ?int $revision ): void {
	$database  = DefinitionStore::database();
	$owners    = new ActiveOwner( $database );
	$publisher = new Publisher( $database, DefinitionStore::open(), new PublicationCheck( $database, new SnapshotBuilder( $database ), LiveCart::quotes(), $owners ), 0.1 );
	$taken     = array();

	do {
		$one     = measure( static fn(): StoredDefinition|CheckProgress => $publisher->step( Operation::publish( 'cable', $lock_version, $revision ) ) );
		$taken[] = $one;
		print_line( sprintf( '    %s, %.2f s, %d statements, %.0f MB', $one[0] instanceof CheckProgress ? "{$one[0]->checked} of {$one[0]->total} checked" : 'published', ...array_slice( $one, 1 ) ) );
	} while ( $one[0] instanceof CheckProgress );

	report( 'publish in steps of 1 s', $taken );
}

$cwchoice_count   = (int) ( $args[0] ?? 5000 );
$cwchoice_longest = 0.0;
$cwchoice_shapes  = array(
	'whole store'                       => array( $cwchoice_count, 0, static fn(): array => array( array( 'all' => true ) ) ),
	'one category'                      => array( $cwchoice_count, 0, static fn(): array => array( array( 'category' => ManyHosts::category() ) ) ),
	'10 variations for each product'    => array( intdiv( $cwchoice_count, 10 ), 10, static fn(): array => array( array( 'category' => ManyHosts::category() ) ) ),
	'100 variations for each product'   => array( intdiv( $cwchoice_count, 100 ), 100, static fn(): array => array( array( 'all' => true ) ) ),
	'one product with every variation'  => array( 1, $cwchoice_count, static fn(): array => array( array( 'all' => true ) ) ),
	'every variation named by a target' => array( intdiv( $cwchoice_count, 10 ), 10, static fn( array $sold ): array => array_map( static fn( int $id ): array => array( 'variationId' => $id ), $sold ) ),
);

if ( isset( $args[1] ) ) {
	$cwchoice_shapes = array_slice( $cwchoice_shapes, (int) $args[1], 1, true );
}

foreach ( $cwchoice_shapes as $cwchoice_name => list( $cwchoice_products, $cwchoice_variations, $cwchoice_targets ) ) {
	clean();
	$cwchoice_sold = ManyHosts::add( $cwchoice_products, $cwchoice_variations );
	$GLOBALS['wpdb']->query( "ANALYZE TABLE {$GLOBALS['wpdb']->posts}, {$GLOBALS['wpdb']->postmeta}, {$GLOBALS['wpdb']->wc_product_meta_lookup}, {$GLOBALS['wpdb']->term_relationships}" );
	$cwchoice_document = DefinitionStore::fixture(
		'cable@7',
		array(
			'targets' => (object) array(
				'include' => array_map( static fn( array $target ): object => (object) $target, $cwchoice_targets( $cwchoice_sold ) ),
				'exclude' => parts( DefinitionStore::fixture( 'cable@7', array( 'targets' => null ) ) ),
			),
		)
	);
	DefinitionStore::open()->create( 'Cable', $cwchoice_document );
	print_line( sprintf( '%s: %d products, %d of them or of their variations are sold', $cwchoice_name, $cwchoice_products, count( $cwchoice_sold ) ) );

	// The second time, the same hosts have the first revision already.
	foreach ( array( null, 7 ) as $cwchoice_revision ) {
		$cwchoice_lock = DefinitionStore::open()->find( 'cable' )->lock_version;

		$cwchoice_longest = max(
			$cwchoice_longest,
			run( 'validate', 'validate', static fn( mixed $answer ): ?array => null === $answer || null !== ( $answer['next'] ?? null ) ? array( 'document' => $cwchoice_document ) + ( null === $answer ? array() : array( 'cursor' => $answer['next'] ) ) : null ),
			run(
				'impact',
				'impact',
				static fn( mixed $answer ): ?array => null === $answer || null !== ( $answer['next'] ?? null ) ? array( 'change' => 'publish' ) + ( null === $answer ? array() : array(
					'cursor' => $answer['next'],
					'basis'  => $answer['basis'],
				) ) : null
			),
			run(
				'publish',
				'publish',
				static fn( mixed $answer ): ?array => null === $answer || isset( $answer['checked'] ) ? array(
					'lockVersion'      => $cwchoice_lock,
					'expectedRevision' => $cwchoice_revision,
				) : null
			)
		);
	}

	publish_in_steps( DefinitionStore::open()->find( 'cable' )->lock_version, 8 );
}

clean();
print_line( sprintf( 'The longest request took %.1f s.', $cwchoice_longest ) );

if ( $cwchoice_longest >= LONGEST ) {
	print_line( sprintf( 'Too long: the limit is %.0f s.', LONGEST ) );
	exit( 1 );
}
