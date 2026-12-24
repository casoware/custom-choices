<?php
/**
 * In place of the add form of a product whose form is on another page. It is hidden when the form follows on the same
 * page.
 *
 * Copy this file to casoware-custom-choices/elsewhere.php in a theme to change it.
 *
 * @var array{id: string, form: string, url: string, product: int, staff: bool} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div id="<?php echo esc_attr( $view['id'] ); ?>" class="cwchoice-elsewhere">
	<style><?php echo esc_html( ":root:has(#{$view['form']}) #{$view['id']} { display: none; }" ); ?></style>
	<?php if ( '' !== $view['url'] ) : ?>
		<p><?php esc_html_e( 'You choose the options of this product on a page of their own.', 'casoware-custom-choices' ); ?></p>
		<p><a class="button wp-element-button" href="<?php echo esc_url( $view['url'] ); ?>"><?php esc_html_e( 'Configure', 'casoware-custom-choices' ); ?></a></p>
	<?php else : ?>
		<p><?php esc_html_e( 'This product cannot be configured here at the moment. Please contact us if you would like to order it.', 'casoware-custom-choices' ); ?></p>
		<?php if ( $view['staff'] ) : ?>
			<p>
				<?php
				/* translators: %s: a shortcode. */
				echo esc_html( sprintf( __( 'Only staff can see this: the form of this product is placed by hand, and it is not on this page. Add the block "Product configurator" or the shortcode %s to a page.', 'casoware-custom-choices' ), "[cwchoice_configurator product=\"{$view['product']}\"]" ) );
				?>
			</p>
		<?php endif; ?>
	<?php endif; ?>
</div>
