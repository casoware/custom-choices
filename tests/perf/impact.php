<?php
/**
 * Measures the impact report and the check before publishing for a definition with many hosts in a test store, and
 * removes the hosts again. It fails when a part of the report or the check takes more memory than PHP often has.
 *
 * Usage: bin/test-env run -- wp eval-file --use-include tests/perf/impact.php [products] [variations] --user=admin
 *
 * Without variations the products are simple ones.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Perf;

use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Quote\ImpactReport;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

/** Megabytes, for PHP as a whole. */
const MOST_MEMORY = 256;

/**
 * @param int $variations Per product; 0 for a simple one.
 */
function add_host( int $number, int $category, int $variations ): int {
	$product = 0 === $variations ? new WC_Product_Simple() : new WC_Product_Variable();
	$product->set_name( "Host $number" );
	$product->set_sku( "HOST-$number" );
	$product->set_category_ids( array( $category ) );

	if ( $product instanceof WC_Product_Simple ) {
		$product->set_regular_price( (string) ( 10 + $number % 90 ) );

		return $product->save();
	}

	$values    = array_map( static fn( int $value ): string => "v$value", range( 1, $variations ) );
	$attribute = new WC_Product_Attribute();
	$attribute->set_name( 'Size' );
	$attribute->set_options( $values );
	$attribute->set_variation( true );
	$product->set_attributes( array( $attribute ) );
	$id = $product->save();

	foreach ( $values as $index => $value ) {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $id );
		$variation->set_attributes( array( 'size' => $value ) );
		$variation->set_sku( "HOST-$number-$value" );
		$variation->set_regular_price( (string) ( 10 + $index ) );
		$variation->save();
	}

	return $id;
}

function echo_line( string $text, int|float ...$numbers ): void {
	fwrite( STDOUT, vsprintf( $text, $numbers ) . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A terminal.
}

/**
 * @param callable(): mixed $work
 * @return array{mixed, float, int, float} Its result, milliseconds, statements and peak memory in MB.
 */
function measure( callable $work ): array {
	memory_reset_peak_usage();
	$queries = $GLOBALS['wpdb']->num_queries;
	$start   = microtime( true );
	$result  = $work();

	return array( $result, ( microtime( true ) - $start ) * 1000, $GLOBALS['wpdb']->num_queries - $queries, memory_get_peak_usage() / MB_IN_BYTES );
}

$cwchoice_count      = (int) ( $args[0] ?? 5000 );
$cwchoice_variations = (int) ( $args[1] ?? 0 );
$cwchoice_category   = (int) wp_insert_term( 'Hosts of a measurement', 'product_cat' )['term_id'];
$cwchoice_hosts      = array();

for ( $cwchoice_number = 1; $cwchoice_number <= $cwchoice_count; $cwchoice_number++ ) {
	$cwchoice_hosts[] = add_host( $cwchoice_number, $cwchoice_category, $cwchoice_variations );

	if ( 0 === $cwchoice_number % 100 ) {
		wp_cache_flush();
	}
}

wp_cache_flush();
$cwchoice_targets = (object) array(
	'include' => array( (object) array( 'category' => $cwchoice_category ) ),
	'exclude' => array(),
);
$cwchoice_stored  = DefinitionStore::publish( 'cable@7', array( 'targets' => $cwchoice_targets ) );
$cwchoice_draft   = json_decode( $cwchoice_stored->draft );
$cwchoice_draft->nodes[3]->hostIncentive->percentOffBps = 1000; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of the document.
$cwchoice_stored                                        = DefinitionStore::open()->save_draft( $cwchoice_stored->key, $cwchoice_stored->lock_version, 'Cable', (string) wp_json_encode( $cwchoice_draft ) );
$cwchoice_after = DefinitionStore::open()->upcoming( $cwchoice_stored );

$cwchoice_database = DefinitionStore::database();
$cwchoice_report   = new ImpactReport( $cwchoice_database, new SnapshotBuilder( $cwchoice_database ), new Evaluator() );
$cwchoice_cursor   = 0;
$cwchoice_basis    = null;
$cwchoice_parts    = array();
$cwchoice_rows     = array( 0, 0 );

echo_line( 'Before: %.0f MB in use.', memory_get_usage() / MB_IN_BYTES );

do {
	list( $cwchoice_page, $cwchoice_ms, $cwchoice_queries, $cwchoice_memory ) = measure( static fn() => $cwchoice_report->page( 'cable', $cwchoice_after, $cwchoice_cursor, ImpactReport::PAGE, $cwchoice_basis ) );

	$cwchoice_parts[] = array( $cwchoice_ms, $cwchoice_queries, $cwchoice_memory );
	$cwchoice_rows    = array( $cwchoice_rows[0] + count( $cwchoice_page->rows ), $cwchoice_rows[1] + $cwchoice_page->counts()['repriced'] );
	$cwchoice_cursor  = $cwchoice_page->next;
	$cwchoice_basis   = $cwchoice_page->basis;
} while ( null !== $cwchoice_cursor );

$cwchoice_times = array_column( $cwchoice_parts, 0 );
sort( $cwchoice_times );
echo_line(
	'Report: %d rows (%d with other prices) in %d parts of %d products; per part median %.0f ms, longest %.0f ms, statements %d to %d; %.1f s in all; peak memory %.0f MB in the first part, %.0f MB at most.',
	$cwchoice_rows[0],
	$cwchoice_rows[1],
	count( $cwchoice_parts ),
	ImpactReport::PAGE,
	$cwchoice_times[ intdiv( count( $cwchoice_times ), 2 ) ],
	end( $cwchoice_times ),
	min( array_column( $cwchoice_parts, 1 ) ),
	max( array_column( $cwchoice_parts, 1 ) ),
	array_sum( $cwchoice_times ) / 1000,
	$cwchoice_parts[0][2],
	max( array_column( $cwchoice_parts, 2 ) )
);

list( $cwchoice_conflicts, $cwchoice_ms, $cwchoice_queries, $cwchoice_memory ) = measure( static fn() => ( new Publisher( $cwchoice_database, DefinitionStore::open(), new PublicationCheck( $cwchoice_database, new SnapshotBuilder( $cwchoice_database ), LiveCart::quotes(), new ActiveOwner( $cwchoice_database ) ) ) )->conflicts( $cwchoice_after ) );
echo_line( 'Check before publishing: %d conflicts, %.0f ms, %d statements, peak memory %.0f MB.', count( $cwchoice_conflicts ), $cwchoice_ms, $cwchoice_queries, $cwchoice_memory );

// The definition is in no cart and no order.
$cwchoice_database->run( 'DELETE FROM %i WHERE definition_id = %d', Database::table( 'scopes' ), $cwchoice_stored->id );
$cwchoice_database->run( 'DELETE FROM %i WHERE definition_id = %d', Database::table( 'refs' ), $cwchoice_stored->id );
$cwchoice_database->run( 'DELETE FROM %i WHERE definition_id = %d', Database::table( 'revisions' ), $cwchoice_stored->id );
$cwchoice_database->run( 'DELETE FROM %i WHERE id = %d', Database::table( 'definitions' ), $cwchoice_stored->id );

foreach ( $cwchoice_hosts as $cwchoice_index => $cwchoice_host ) {
	wc_get_product( $cwchoice_host )->delete( true );

	if ( 0 === $cwchoice_index % 100 ) {
		wp_cache_flush();
	}
}

wp_delete_term( $cwchoice_category, 'product_cat' );
echo_line( 'Products left: %d.', (int) $cwchoice_database->value( "SELECT COUNT(*) FROM %i WHERE post_title LIKE 'Host %%'", Database::store_table( 'posts' ) ) );

$cwchoice_memory = max( $cwchoice_memory, ...array_column( $cwchoice_parts, 2 ) );

if ( $cwchoice_rows[0] < $cwchoice_count || $cwchoice_memory >= MOST_MEMORY ) {
	echo_line( 'Too much: %.0f MB for %d rows, and the limit is %d MB.', $cwchoice_memory, $cwchoice_rows[0], MOST_MEMORY );
	exit( 1 );
}
