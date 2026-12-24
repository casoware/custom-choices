<?php
/**
 * What follows every control: help, the reason why it is closed, and what is wrong with it.
 *
 * @var array{id: string, help: string, reason: string, error: string} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( '' !== $view['help'] ) {
	printf( '<p class="cwchoice-help" id="%s-help">%s</p>', esc_attr( $view['id'] ), esc_html( $view['help'] ) );
}

if ( '' !== $view['reason'] ) {
	printf( '<p class="cwchoice-reason" id="%s-reason">%s</p>', esc_attr( $view['id'] ), esc_html( $view['reason'] ) );
}

printf( '<p class="cwchoice-error" id="%s-error" data-cwchoice-error%s>%s</p>', esc_attr( $view['id'] ), '' === $view['error'] ? ' hidden' : '', esc_html( $view['error'] ) );
