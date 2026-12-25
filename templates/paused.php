<?php
/**
 * In place of the choices of a product while the shop accepts no new configurations.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<div class="cwchoice-not-available">
	<p><?php esc_html_e( 'The options of this product cannot be chosen at the moment.', 'casoware-custom-choices' ); ?></p>
	<?php if ( current_user_can( 'edit_products' ) ) : // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce. ?>
		<p><?php esc_html_e( 'Only staff can see this: new configurations are paused in the settings of Casoware Custom Choices.', 'casoware-custom-choices' ); ?></p>
	<?php endif; ?>
</div>
