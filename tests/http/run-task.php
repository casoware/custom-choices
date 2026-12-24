<?php
/**
 * The process behind Worker: php run-task.php <method of Tasks> <arguments as JSON> [path of the site in a network]
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Tests\Http\Tasks;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( isset( $argv[3] ) ) {
	// wp-config.php of the test store knows no network, so that other tests keep a single store.
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	define( 'DOMAIN_CURRENT_SITE', 'shop.test' );
	define( 'PATH_CURRENT_SITE', '/' );
	define( 'SITE_ID_CURRENT_SITE', 1 );
	define( 'BLOG_ID_CURRENT_SITE', 1 );
	$_SERVER['REQUEST_URI'] = $argv[3];
}

require_once dirname( __DIR__ ) . '/bootstrap.php';

echo "ready\n";
fgets( STDIN );
echo wp_json_encode( Tasks::{$argv[1]}( ...json_decode( $argv[2], true ) ) );
