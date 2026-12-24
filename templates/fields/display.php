<?php
/**
 * Something to read or to look at between the controls. It has no answer.
 *
 * @var array{path: string, state: string, type: string, label: string, help: string, content: string, image: string} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-display cwchoice-display--<?php echo esc_attr( $view['type'] ); ?>" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>">
	<?php
	if ( 'section' === $view['type'] ) {
		printf( '<h2 class="cwchoice-section">%s</h2>', esc_html( $view['label'] ) );
	} elseif ( 'heading' === $view['type'] ) {
		printf( '<h3 class="cwchoice-heading">%s</h3>', esc_html( $view['label'] ) );
	} elseif ( 'separator' === $view['type'] ) {
		echo '<hr>';
	} elseif ( 'image' === $view['type'] ) {
		echo wp_kses_post( $view['image'] );
	}

	if ( 'html' === $view['type'] ) {
		echo wp_kses_post( $view['content'] );
	} elseif ( '' !== $view['content'] ) {
		echo wp_kses_post( wpautop( esc_html( $view['content'] ) ) );
	} elseif ( 'paragraph' === $view['type'] ) {
		printf( '<p>%s</p>', esc_html( $view['label'] ) );
	}

	if ( '' !== $view['help'] ) {
		printf( '<p class="cwchoice-help">%s</p>', esc_html( $view['help'] ) );
	}
	?>
</div>
