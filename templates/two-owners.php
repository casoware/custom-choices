<?php
/**
 * In place of the add form of a product that has choices while another plugin charges for options of it, too.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<div class="cwchoice-not-available">
	<p><?php esc_html_e( 'This product is not available at the moment.', 'casoware-custom-choices' ); ?></p>
	<?php if ( current_user_can( 'edit_products' ) ) : // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce. ?>
		<p><?php esc_html_e( 'Only staff can see this: another plugin charges for options of this product, and it has choices as well. The product screen says what to do.', 'casoware-custom-choices' ); ?></p>
	<?php endif; ?>
</div>
