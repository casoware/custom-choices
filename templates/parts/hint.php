<?php
/**
 * What an answer may be, and what it costs.
 *
 * @var array{id: string, limits: string, price: string} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$cwchoice_hint = implode( ' · ', array_filter( array( $view['limits'], $view['price'] ) ) );

if ( '' !== $cwchoice_hint ) {
	printf( '<p class="cwchoice-hint" id="%s-hint">%s</p>', esc_attr( $view['id'] ), esc_html( $cwchoice_hint ) );
}
