<?php
/**
 * In place of the add form of a product that is not sold on its own.
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Policy\SalesPolicy;

defined( 'ABSPATH' ) || exit;
?>
<p class="cwchoice-not-sold-alone">
	<?php
	esc_html_e( 'This product is not sold on its own.', 'casoware-custom-choices' );

	if ( ! SalesPolicy::is_public() ) {
		echo ' ';
		esc_html_e( 'Only staff can see this page.', 'casoware-custom-choices' );
	}
	?>
</p>
