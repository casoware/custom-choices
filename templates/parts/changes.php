<?php
/**
 * How a product that is ordered again differs from the one of the earlier order.
 *
 * @var array{order: string, texts: list<string>} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-changes">
	<?php if ( array() === $view['texts'] ) : ?>
		<p>
			<?php
			/* translators: %s: number of an order. */
			echo esc_html( sprintf( __( 'Nothing has changed since your order %s.', 'casoware-custom-choices' ), $view['order'] ) );
			?>
		</p>
	<?php else : ?>
		<p class="cwchoice-changes__title">
			<?php
			/* translators: %s: number of an order. */
			echo esc_html( sprintf( __( 'Since your order %s:', 'casoware-custom-choices' ), $view['order'] ) );
			?>
		</p>
		<ul>
			<?php foreach ( $view['texts'] as $cwchoice_text ) : ?>
				<li><?php echo esc_html( $cwchoice_text ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</div>
