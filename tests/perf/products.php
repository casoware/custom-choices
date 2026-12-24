<?php
/**
 * Measures the search for products in a test store with a large catalog, and removes the products again. It fails when
 * one of the searches takes too long. The median counts, so that a pause of the machine does not decide.
 *
 * Usage: bin/test-env run -- wp eval-file --use-include tests/perf/products.php [products] [variable products] [variations] --user=admin
 *
 * It writes simple rows into the tables of the store: WooCommerce would need an hour for as many products. Only for a
 * disposable store.
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- It fills and empties tables.

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Perf;

use Casoware\CustomChoices\Catalog\ProductQuery;
use Casoware\CustomChoices\Catalog\ProductSearch;
use Casoware\CustomChoices\Storage\Database;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

const FIRST = 1000000;
const BATCH = 500;

/** Milliseconds for a search. */
const LONGEST = 1000;

/**
 * @param string                  $table
 * @param list<string>            $columns
 * @param list<list<int|string>>  $rows
 */
function insert( string $table, array $columns, array $rows ): void {
	$wpdb = $GLOBALS['wpdb'];

	foreach ( array_chunk( $rows, BATCH ) as $chunk ) {
		$values = implode( ', ', array_map( static fn( array $row ): string => '(' . implode( ', ', array_map( static fn( int|string $value ): string => is_int( $value ) ? (string) $value : "'" . esc_sql( $value ) . "'", $row ) ) . ')', $chunk ) );
		$wpdb->query( "INSERT INTO $table (" . implode( ', ', $columns ) . ") VALUES $values" ); // phpcs:ignore WordPress.DB.PreparedSQL -- Numbers and escaped texts of this file.
	}
}

function clean(): void {
	global $wpdb;

	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->posts WHERE ID >= %d", FIRST ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE post_id >= %d", FIRST ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->wc_product_meta_lookup WHERE product_id >= %d", FIRST ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->term_relationships WHERE object_id >= %d", FIRST ) );
}

function print_line( string $text ): void {
	fwrite( STDOUT, $text . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A terminal.
}

$wpdb                = $GLOBALS['wpdb']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- The same one.
$cwchoice_simple     = (int) ( $args[0] ?? 8000 );
$cwchoice_variable   = (int) ( $args[1] ?? 2000 );
$cwchoice_variations = (int) ( $args[2] ?? 10 );

clean();

$cwchoice_words = array( 'Copper', 'Braided', 'Shielded', 'Slim', 'Heavy', 'Outdoor', 'Flexible', 'Marine' );
$cwchoice_kinds = array( 'Cable', 'Sleeve', 'Adapter', 'Bracket', 'Label', 'Clamp', 'Housing' );
$cwchoice_type  = static fn( string $slug ): int => (int) get_term_by( 'slug', $slug, 'product_type' )->term_taxonomy_id;
$cwchoice_types = array( $cwchoice_type( 'simple' ), $cwchoice_type( 'variable' ) );
$cwchoice_posts = array();
$cwchoice_meta  = array();
$cwchoice_sku   = array();
$cwchoice_terms = array();
$cwchoice_id    = FIRST;
$cwchoice_last  = 0;
$cwchoice_now   = current_time( 'mysql', true );

$cwchoice_add = static function ( int $parent, string $name, string $excerpt, string $sku, array $meta ) use ( &$cwchoice_posts, &$cwchoice_meta, &$cwchoice_sku, &$cwchoice_id, $cwchoice_now ): int {
	$id               = $cwchoice_id++;
	$cwchoice_posts[] = array( $id, 0 === $parent ? 'product' : 'product_variation', $name, $excerpt, "p-$id", 'publish', $parent, $cwchoice_now, $cwchoice_now, $cwchoice_now, $cwchoice_now, str_repeat( 'A text about the product. ', 0 === $parent ? 40 : 0 ), '', '', '' );
	$cwchoice_sku[]   = array( $id, $sku, 12, 12, 'instock' );

	foreach ( $meta + array(
		'_sku'           => $sku,
		'_price'         => '12',
		'_regular_price' => '12',
		'_stock_status'  => 'instock',
		'_manage_stock'  => 'no',
	) as $key => $value ) {
		$cwchoice_meta[] = array( $id, $key, $value );
	}

	return $id;
};

for ( $cwchoice_number = 0; $cwchoice_number < $cwchoice_simple + $cwchoice_variable; $cwchoice_number++ ) {
	$cwchoice_name    = $cwchoice_words[ $cwchoice_number % 8 ] . ' ' . $cwchoice_kinds[ $cwchoice_number % 7 ] . " $cwchoice_number";
	$cwchoice_is_one  = $cwchoice_number < $cwchoice_simple;
	$cwchoice_values  = array_map( static fn( int $value ): string => "v$value", range( 1, max( 1, $cwchoice_variations ) ) );
	$cwchoice_parent  = $cwchoice_add(
		0,
		$cwchoice_name,
		'',
		"PERF-$cwchoice_number",
		$cwchoice_is_one ? array() : array(
			'_product_attributes' => serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- The format of WordPress.
				array(
					'size' => array(
						'name'         => 'Size',
						'value'        => implode( ' | ', $cwchoice_values ),
						'position'     => 0,
						'is_visible'   => 1,
						'is_variation' => 1,
						'is_taxonomy'  => 0,
					),
				)
			),
		)
	);
	$cwchoice_last    = $cwchoice_parent;
	$cwchoice_terms[] = array( $cwchoice_parent, $cwchoice_types[ $cwchoice_is_one ? 0 : 1 ], 0 );

	foreach ( $cwchoice_is_one ? array() : $cwchoice_values as $cwchoice_value ) {
		$cwchoice_add( $cwchoice_parent, "$cwchoice_name - $cwchoice_value", "Size: $cwchoice_value", "PERF-$cwchoice_number-$cwchoice_value", array( 'attribute_size' => $cwchoice_value ) );
	}
}

insert( $wpdb->posts, array( 'ID', 'post_type', 'post_title', 'post_excerpt', 'post_name', 'post_status', 'post_parent', 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt', 'post_content', 'to_ping', 'pinged', 'post_content_filtered' ), $cwchoice_posts );
insert( $wpdb->postmeta, array( 'post_id', 'meta_key', 'meta_value' ), $cwchoice_meta );
insert( $wpdb->wc_product_meta_lookup, array( 'product_id', 'sku', 'min_price', 'max_price', 'stock_status' ), $cwchoice_sku );
insert( $wpdb->term_relationships, array( 'object_id', 'term_taxonomy_id', 'term_order' ), $cwchoice_terms );
$wpdb->query( "ANALYZE TABLE $wpdb->posts, $wpdb->postmeta, $wpdb->wc_product_meta_lookup, $wpdb->term_relationships" );

print_line( sprintf( '%d products and %d variations, database %s', $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'product'" ), $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'product_variation'" ), $wpdb->db_version() ) );

$cwchoice_search = new ProductSearch( new Database( $wpdb ) );
$cwchoice_slow   = array();

foreach ( array(
	'nothing typed'            => new ProductQuery(),
	'one word, 1 row'          => new ProductQuery( search: 'copper', per_page: 1 ),
	'one word, 20 rows'        => new ProductQuery( search: 'copper' ),
	'one word, 100 rows'       => new ProductQuery( search: 'copper', per_page: 100 ),
	'page 50 of it'            => new ProductQuery( search: 'copper', page: 50 ),
	'three words, a variation' => new ProductQuery( search: 'v3 cable shielded' ),
	'a word that nothing has'  => new ProductQuery( search: 'zzzz' ),
	'eight words'              => new ProductQuery( search: 'a b c d e f g h' ),
	'the exact SKU'            => new ProductQuery( search: 'PERF-9000-v5' ),
	'the ID'                   => new ProductQuery( search: (string) ( FIRST + 5000 ) ),
	'variations of a product'  => new ProductQuery( parent: $cwchoice_last ),
	'100 products by ID'       => new ProductQuery( ids: range( FIRST, FIRST + 99 ), per_page: 100 ),
) as $cwchoice_name => $cwchoice_query ) {
	$cwchoice_times = array();

	for ( $cwchoice_round = 0; $cwchoice_round < 5; $cwchoice_round++ ) {
		wp_cache_flush();
		wp_load_alloptions();
		$cwchoice_before  = $wpdb->num_queries;
		$cwchoice_start   = microtime( true );
		$cwchoice_page    = $cwchoice_search->page( $cwchoice_query );
		$cwchoice_times[] = ( microtime( true ) - $cwchoice_start ) * 1000;
		$cwchoice_queries = $wpdb->num_queries - $cwchoice_before;
	}

	sort( $cwchoice_times );

	if ( $cwchoice_times[2] >= LONGEST ) {
		$cwchoice_slow[] = $cwchoice_name;
	}

	print_line( sprintf( '%-26s %5.0f ms (slowest of 5: %5.0f), %2d statements, %3d of %5d rows', $cwchoice_name, $cwchoice_times[2], $cwchoice_times[4], $cwchoice_queries, count( $cwchoice_page->products ), $cwchoice_page->total ) );
}

$cwchoice_statements = array();
add_filter(
	'query',
	static function ( string $query ) use ( &$cwchoice_statements ): string {
		$cwchoice_statements[] = $query;
		return $query;
	}
);
$cwchoice_search->page( new ProductQuery( search: 'copper' ) );
remove_all_filters( 'query' );

foreach ( array_slice( array_values( array_filter( $cwchoice_statements, static fn( string $query ): bool => str_contains( $query, ' LIKE ' ) ) ), 0, 2 ) as $cwchoice_index => $cwchoice_statement ) {
	print_line( 0 === $cwchoice_index ? 'Plan of the page:' : 'Plan of the count:' );

	foreach ( $wpdb->get_results( "EXPLAIN $cwchoice_statement", ARRAY_A ) as $cwchoice_row ) { // phpcs:ignore WordPress.DB.PreparedSQL -- As it ran.
		print_line( '  ' . implode( ' | ', array_map( static fn( string $name, mixed $value ): string => "$name=" . ( $value ?? '-' ), array_keys( $cwchoice_row ), $cwchoice_row ) ) );
	}
}

clean();
wp_cache_flush();

if ( array() !== $cwchoice_slow ) {
	print_line( sprintf( 'Longer than %d ms: %s.', LONGEST, implode( ', ', $cwchoice_slow ) ) );
	exit( 1 );
}
