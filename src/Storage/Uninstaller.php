<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

/**
 * Removes the configuration when the plugin is deleted, on every site whose settings ask for it.
 *
 * Orders, products and their metadata stay in every case.
 */
final class Uninstaller {
	public const SETTINGS = 'cwchoice_settings';

	/** Only the value true deletes. */
	public const DELETE = 'delete_on_uninstall';

	/**
	 * @param list<string> $capabilities Removed from every role that has them.
	 * @param list<string> $indexes      Keys of post metadata that can be made again from the content.
	 * @param list<string> $options      Further options.
	 */
	public static function run( array $capabilities, array $indexes, array $options ): void {
		Database::on_every_site( static fn() => self::clean_site( $capabilities, $indexes, $options ) );
	}

	/**
	 * @param list<string> $capabilities
	 * @param list<string> $indexes
	 * @param list<string> $options
	 */
	private static function clean_site( array $capabilities, array $indexes, array $options ): void {
		$settings = get_option( self::SETTINGS );

		if ( ! is_array( $settings ) || true !== ( $settings[ self::DELETE ] ?? null ) ) {
			return;
		}

		$database = new Database( $GLOBALS['wpdb'] );

		foreach ( Schema::TABLES as $table ) {
			$database->run( 'DROP TABLE IF EXISTS %i', Database::table( $table ) );
		}

		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( $capabilities as $capability ) {
				$role->remove_cap( $capability );
			}
		}

		array_map( delete_post_meta_by_key( ... ), $indexes );
		array_map( delete_option( ... ), $options );

		// The settings go last, so that an interrupted removal can be repeated.
		delete_option( Migrator::OPTION );
		delete_option( self::SETTINGS );
	}
}
