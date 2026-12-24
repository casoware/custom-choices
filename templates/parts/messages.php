<?php
/**
 * What is wrong, or what to do next. It gets the focus, so it needs its ID and tabindex.
 *
 * @var array{id: string, errors: list<array{message: string, target: string}>, notice: string} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div id="<?php echo esc_attr( $view['id'] ); ?>" class="cwchoice-messages" tabindex="-1" data-cwchoice-messages>
	<?php if ( array() !== $view['errors'] ) : ?>
		<div class="cwchoice-errors" role="alert">
			<p class="cwchoice-errors__title"><?php esc_html_e( 'Please check your choices:', 'casoware-custom-choices' ); ?></p>
			<ul>
				<?php foreach ( $view['errors'] as $cwchoice_error ) : ?>
					<li>
						<?php if ( '' === $cwchoice_error['target'] ) : ?>
							<?php echo esc_html( $cwchoice_error['message'] ); ?>
						<?php else : ?>
							<a href="#<?php echo esc_attr( $cwchoice_error['target'] ); ?>"><?php echo esc_html( $cwchoice_error['message'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php elseif ( '' !== $view['notice'] ) : ?>
		<p class="cwchoice-notice"><?php echo esc_html( $view['notice'] ); ?></p>
	<?php endif; ?>
</div>
