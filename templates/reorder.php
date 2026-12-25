<?php
/**
 * Above the cart: configured products of an earlier order that the shopper has yet to review.
 *
 * Copy this file to casoware-custom-choices/reorder.php in a theme to change it.
 *
 * @var array{builds: list<array{name: string, order: string, problem: string, link: string, url: string, drop: string}>} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<section class="cwchoice-reorder" aria-labelledby="cwchoice-reorder-title">
	<p id="cwchoice-reorder-title" class="cwchoice-reorder__title"><?php esc_html_e( 'From your earlier order', 'casoware-custom-choices' ); ?></p>
	<p><?php esc_html_e( 'Please check your choices and today\'s price. Until then these products are not in your cart.', 'casoware-custom-choices' ); ?></p>
	<ul role="list">
		<?php foreach ( $view['builds'] as $cwchoice_build ) : ?>
			<li>
				<span>
					<strong><?php echo esc_html( $cwchoice_build['name'] ); ?></strong>
					<?php if ( '' !== $cwchoice_build['order'] ) : ?>
						<?php
						/* translators: %s: number of an order. */
						echo esc_html( sprintf( __( '(order %s)', 'casoware-custom-choices' ), $cwchoice_build['order'] ) );
						?>
					<?php endif; ?>
					<?php if ( '' !== $cwchoice_build['problem'] ) : ?>
						<br><?php echo esc_html( $cwchoice_build['problem'] ); ?>
					<?php endif; ?>
				</span>
				<?php if ( '' !== $cwchoice_build['link'] ) : ?>
					<a class="button wp-element-button" href="<?php echo esc_url( $cwchoice_build['url'] ); ?>"><?php echo esc_html( $cwchoice_build['link'] ); ?><span class="screen-reader-text">: <?php echo esc_html( $cwchoice_build['name'] ); ?></span></a>
				<?php endif; ?>
				<a href="<?php echo esc_url( $cwchoice_build['drop'] ); ?>"><?php esc_html_e( 'Remove from this list', 'casoware-custom-choices' ); ?><span class="screen-reader-text">: <?php echo esc_html( $cwchoice_build['name'] ); ?></span></a>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
