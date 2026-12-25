<?php
/**
 * In place of the add form of a product that would lack a part, because the definition with it is paused or in the trash.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<div class="cwchoice-not-available">
	<p><?php esc_html_e( 'The options of this product cannot be chosen at the moment.', 'casoware-custom-choices' ); ?></p>
	<?php if ( current_user_can( 'edit_products' ) ) : // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce. ?>
		<p><?php esc_html_e( 'Only staff can see this: the definition with the required parts of this product is paused or in the trash, so nobody can buy it. Publish or resume the definition. To sell the product without its parts, take it out of the products of the definition and publish that.', 'casoware-custom-choices' ); ?></p>
	<?php endif; ?>
</div>
