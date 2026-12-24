<?php
/**
 * Plugin Name:       Casoware Custom Choices
 * Description:       Product options, accessories, kits and guided builds for WooCommerce, in which every paid or supplied choice is a real product with its own SKU, price and stock.
 * x-release-please-start-version
 * Version:           0.0.0
 * x-release-please-end
 * Plugin URI:        https://github.com/casoware/custom-choices
 * Author:            casoware
 * Author URI:        https://github.com/casoware
 * Requires at least: 7.1
 * Requires PHP:      8.3
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.3
 * WC tested up to:   11.4
 * Update URI:        https://github.com/casoware/custom-choices
 * Text Domain:       casoware-custom-choices
 * License:           MIT
 * License URI:       https://opensource.org/license/mit
 *
 * @package           CasowareCustomChoices
 */

defined( 'ABSPATH' ) || exit;

define( 'CWCHOICE_VERSION', '0.0.0' ); // x-release-please-version
define( 'CWCHOICE_FILE', __FILE__ );
define( 'CWCHOICE_PATH', plugin_dir_path( __FILE__ ) );

require_once CWCHOICE_PATH . 'src/Autoloader.php';

\Casoware\CustomChoices\Autoloader::register();

register_activation_hook( __FILE__, array( \Casoware\CustomChoices\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \Casoware\CustomChoices\Plugin::class, 'deactivate' ) );

\Casoware\CustomChoices\Plugin::boot();

// GITHUB UPDATER: a WordPress.org build leaves out this line, src/Updater/ and the Update URI header.
\Casoware\CustomChoices\Updater\GitHubReleaseUpdater::register();
