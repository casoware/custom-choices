<?php
/**
 * A second plugin that prices products: it charges the options stored in "_product_addons". Log channel
 * "price-owner": one entry per cart line it raised.
 *
 * It takes the chosen option from the request field "addon-<group ID>", or the default of the group, and
 * adds the amount to the price of each unit. Its class then exists for the rest of the process, so tests
 * that switch it on belong in the "http" suite.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Doubles;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/store.php';

if ( '' !== option( 'price_owner' ) ) {
	require_once __DIR__ . '/lib/WC_Product_Addons.php';
	\WC_Product_Addons::register();
}
