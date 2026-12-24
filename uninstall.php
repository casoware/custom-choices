<?php
/**
 * WordPress runs this file when the plugin is deleted. Nothing is removed unless the setting
 * "Delete configuration on uninstall" is on.
 *
 * @package CasowareCustomChoices
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Autoloader.php';

\Casoware\CustomChoices\Autoloader::register();
\Casoware\CustomChoices\Storage\Uninstaller::run(
	\Casoware\CustomChoices\Plugin::CAPABILITIES,
	array( \Casoware\CustomChoices\Storefront\FormPlaces::META ),
	array( \Casoware\CustomChoices\Admin\ProductWatch::OPTION )
);
