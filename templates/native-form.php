<?php
/**
 * WooCommerce includes this in place of the add form of a product whose form was placed somewhere else. The markup is
 * in elsewhere.php.
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Placement;

defined( 'ABSPATH' ) || exit;

Placement::point( (int) $GLOBALS['product']->get_id() );
