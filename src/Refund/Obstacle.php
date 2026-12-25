<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** Why returned units do not go back into stock although WooCommerce took them from there. */
enum Obstacle: string {
	/** The item of the order names another product or variation than the one that was sold. */
	case Product = 'product';

	/** The units of the product are counted elsewhere than when it was sold, or nobody recorded where that was. */
	case Owner = 'owner';
}
