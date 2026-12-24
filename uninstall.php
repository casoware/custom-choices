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
	array( \Casoware\CustomChoices\Storefront\FormPlaces::META, \Casoware\CustomChoices\Import\Records::META ),
	array( \Casoware\CustomChoices\Admin\ProductWatch::OPTION, \Casoware\CustomChoices\Catalog\OwnerConflicts::OPTION, \Casoware\CustomChoices\Import\WorkingImport::OPTION ),
	array( \Casoware\CustomChoices\Import\Records::BACKUP => \Casoware\CustomChoices\Import\StoreReader::GROUPS )
);
