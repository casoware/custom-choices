<?php
/**
 * Loads the running store into the PHPUnit process. Used by the suites "integration" and "http".
 */

declare( strict_types=1 );

use Composer\Autoload\ClassLoader;

if ( ! is_readable( '/var/www/html/wp-load.php' ) ) {
	throw new RuntimeException( 'This suite needs a test store: bin/test-env up, then bin/test-env run -- vendor/bin/phpunit --testsuite <suite>' );
}

// The plugin loads its own classes, also when the store runs a built zip instead of this checkout.
foreach ( ClassLoader::getRegisteredLoaders() as $cwchoice_loader ) {
	$cwchoice_loader->setPsr4( 'Casoware\\CustomChoices\\', array() );
}

$_SERVER['HTTP_HOST']       = 'shop.test';
$_SERVER['SERVER_NAME']     = 'shop.test';
$_SERVER['REQUEST_URI']   ??= '/';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REMOTE_ADDR']     = '192.0.2.1';
$_SERVER['HTTP_USER_AGENT'] = 'PHPUnit';

// PHPUnit includes this file inside a method, and wp-config.php sets the prefix as a plain variable.
global $table_prefix;

require_once '/var/www/html/wp-load.php'; // @phpstan-ignore requireOnce.fileNotFound

// WordPress hides errors. A fatal error in a test must reach the terminal.
ini_set( 'display_errors', '1' ); // phpcs:ignore WordPress.PHP.IniSet
