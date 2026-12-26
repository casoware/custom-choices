<?php
/**
 * Choices that the form had to leave out, because others made them impossible, and numbers that nobody can choose and
 * that are not the same any more. The script shows this part beside the control that changed and reads it to screen
 * readers. The attribute "data-cwchoice-removed" names the controls that it has to show anew.
 *
 * @var array{removed: list<array{path: string, text: string}>, numbers: list<array{path: string, text: string}>} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-removed" data-cwchoice-removed="<?php echo esc_attr( implode( ' ', array_unique( array_column( array_merge( $view['removed'], $view['numbers'] ), 'path' ) ) ) ); ?>">
	<?php if ( array() !== $view['removed'] ) : ?>
		<p class="cwchoice-removed__title"><?php echo esc_html( _n( 'This choice was removed:', 'These choices were removed:', count( $view['removed'] ), 'casoware-custom-choices' ) ); ?></p>
		<ul>
			<?php foreach ( $view['removed'] as $cwchoice_choice ) : ?>
				<li><?php echo esc_html( $cwchoice_choice['text'] ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php if ( array() !== $view['numbers'] ) : ?>
		<p class="cwchoice-removed__title"><?php esc_html_e( 'This is different now:', 'casoware-custom-choices' ); ?></p>
		<ul>
			<?php foreach ( $view['numbers'] as $cwchoice_number ) : ?>
				<li><?php echo esc_html( $cwchoice_number['text'] ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
