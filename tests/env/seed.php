<?php
/**
 * Settings, pages, users and the synthetic catalog of the test store. setup.sh includes it with
 * WP-CLI; a second run changes nothing.
 */

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Env;

use Casoware\CustomChoices\Tests\Support\StoreCatalog;
use RuntimeException;
use WC_Install;
use WC_Shipping_Zone;
use WC_Shipping_Zones;
use WC_Tax;

use function Casoware\CustomChoices\Tests\Doubles\use_checkout;

require_once dirname( __DIR__ ) . '/Support/StoreCatalog.php';

$cwchoice_options = array(
	'woocommerce_coming_soon'                           => 'no',
	'woocommerce_onboarding_profile'                    => array( 'skipped' => true ),
	'woocommerce_task_list_hidden'                      => 'yes',
	'woocommerce_show_marketplace_suggestions'          => 'no',
	'woocommerce_allow_tracking'                        => 'no',
	'woocommerce_store_address'                         => '100 Example Street',
	'woocommerce_store_city'                            => 'Springfield',
	'woocommerce_store_postcode'                        => '62701',
	'woocommerce_default_country'                       => 'US:IL',
	'woocommerce_currency'                              => 'USD',
	'woocommerce_price_num_decimals'                    => '2',
	'woocommerce_weight_unit'                           => 'g',
	'woocommerce_calc_taxes'                            => 'yes',
	'woocommerce_prices_include_tax'                    => 'no',
	'woocommerce_tax_based_on'                          => 'shipping',
	'woocommerce_tax_display_shop'                      => 'excl',
	'woocommerce_tax_display_cart'                      => 'excl',
	'woocommerce_manage_stock'                          => 'yes',
	'woocommerce_enable_guest_checkout'                 => 'yes',
	'woocommerce_enable_checkout_login_reminder'        => 'yes',
	'woocommerce_enable_signup_and_login_from_checkout' => 'yes',
	'woocommerce_custom_orders_table_enabled'           => 'hpos' === getenv( 'CWCHOICE_STORAGE' ) ? 'yes' : 'no',
	'woocommerce_custom_orders_table_data_sync_enabled' => 'no',
	'woocommerce_cod_settings'                          => array(
		'enabled' => 'yes',
		'title'   => 'Cash on delivery',
	),
	'blogdescription'                                   => '',
);

foreach ( $cwchoice_options as $cwchoice_name => $cwchoice_value ) {
	update_option( $cwchoice_name, $cwchoice_value );
}

delete_transient( '_wc_activation_redirect' );

// Cart and checkout exist twice, as blocks and as shortcodes. The theme decides which pair the store
// uses; a test can switch by changing the two page options.
WC_Install::create_pages();

foreach ( array( 'cart', 'checkout' ) as $cwchoice_page ) {
	$cwchoice_block = get_page_by_path( $cwchoice_page );

	if ( null === $cwchoice_block ) {
		throw new RuntimeException( "WooCommerce did not create the page $cwchoice_page" );
	}

	update_option( "cwchoice_test_block_{$cwchoice_page}_page_id", $cwchoice_block->ID );
	wc_create_page( "classic-$cwchoice_page", "cwchoice_test_classic_{$cwchoice_page}_page_id", ucfirst( "classic $cwchoice_page" ), "<!-- wp:shortcode -->[woocommerce_$cwchoice_page]<!-- /wp:shortcode -->" );
}

use_checkout( (string) getenv( 'CWCHOICE_THEME' ) );

// Illinois pays 10 percent, or 5 percent for the class "Reduced rate".
foreach ( array(
	''             => '10.0000',
	'reduced-rate' => '5.0000',
) as $cwchoice_class => $cwchoice_rate ) {
	if ( array() === WC_Tax::get_rates_for_tax_class( $cwchoice_class ) ) {
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'US',
				'tax_rate_state'    => 'IL',
				'tax_rate'          => $cwchoice_rate,
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => $cwchoice_class,
			)
		);
	}
}

// One zone: a flat rate, free shipping for a coupon that grants it, and the carrier double.
if ( array() === WC_Shipping_Zones::get_zones() ) {
	$cwchoice_zone = new WC_Shipping_Zone();
	$cwchoice_zone->set_zone_name( 'United States' );
	$cwchoice_zone->add_location( 'US', 'country' );
	$cwchoice_zone->save();

	$cwchoice_flat = $cwchoice_zone->add_shipping_method( 'flat_rate' );
	$cwchoice_free = $cwchoice_zone->add_shipping_method( 'free_shipping' );
	$cwchoice_zone->add_shipping_method( 'cwchoice_test_carrier' );

	update_option(
		"woocommerce_flat_rate_{$cwchoice_flat}_settings",
		array(
			'title'      => 'Flat rate',
			'tax_status' => 'none',
			'cost'       => '12.00',
		)
	);
	update_option(
		"woocommerce_free_shipping_{$cwchoice_free}_settings",
		array(
			'title'    => 'Free shipping',
			'requires' => 'coupon',
		)
	);
}

foreach ( array(
	'customer' => 'customer',
	'manager'  => 'shop_manager',
) as $cwchoice_login => $cwchoice_role ) {
	if ( false === username_exists( $cwchoice_login ) ) {
		$cwchoice_user = wp_insert_user(
			array(
				'user_login' => $cwchoice_login,
				'user_pass'  => $cwchoice_login,
				'user_email' => "$cwchoice_login@shop.test",
				'role'       => $cwchoice_role,
			)
		);

		if ( is_wp_error( $cwchoice_user ) ) {
			throw new RuntimeException( $cwchoice_user->get_error_message() );
		}
	}
}

StoreCatalog::seed( StoreCatalog::fixtures() );
