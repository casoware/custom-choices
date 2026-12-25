<?php
/**
 * The name of a control, with the mark for a required one, and for products that nobody has to take.
 *
 * @var array{label: string, required: bool, optional?: bool} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

echo esc_html( $view['label'] );

if ( $view['required'] ) {
	printf( ' <span class="cwchoice-required">(%s)</span>', esc_html__( 'required', 'casoware-custom-choices' ) );
} elseif ( $view['optional'] ?? false ) {
	printf( ' <span class="cwchoice-required">(%s)</span>', esc_html__( 'optional', 'casoware-custom-choices' ) );
}
