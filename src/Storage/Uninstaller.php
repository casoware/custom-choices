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
	 * @param list<string>          $capabilities Removed from every role that has them.
	 * @param list<string>          $indexes      Keys of post metadata that is of no use without the plugin.
	 * @param list<string>          $options      Further options.
	 * @param array<string, string> $put_aside    Keys of post metadata of others that was put aside => the keys it gets back.
	 */
	public static function run( array $capabilities, array $indexes, array $options, array $put_aside ): void {
		Database::on_every_site( static fn() => self::clean_site( $capabilities, $indexes, $options, $put_aside ) );
	}

	/**
	 * @param list<string>          $capabilities
	 * @param list<string>          $indexes
	 * @param list<string>          $options
	 * @param array<string, string> $put_aside
	 */
	private static function clean_site( array $capabilities, array $indexes, array $options, array $put_aside ): void {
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

		foreach ( $put_aside as $key => $original ) {
			self::give_back( $database, $key, $original );
		}

		array_map( delete_post_meta_by_key( ... ), $indexes );
		array_map( delete_option( ... ), $options );
		( new CheckRecords( $database ) )->delete_all();
		( new InForce( $database ) )->delete_all();

		// The settings go last, so that an interrupted removal can be repeated.
		delete_option( Repair::OPTION );
		delete_option( Definitions::PUBLISHED );
		delete_option( Migrator::OPTION );
		delete_option( self::SETTINGS );
	}

	/**
	 * Give metadata its key back, with every byte of its value. Where the product has a value under that key again,
	 * the newer one counts and the older one stays aside.
	 */
	private static function give_back( Database $database, string $key, string $original ): void {
		$postmeta = Database::store_table( 'postmeta' );

		foreach ( $database->rows( 'SELECT meta_id, post_id FROM %i WHERE meta_key = %s ORDER BY meta_id', $postmeta, $key ) as $row ) {
			if ( in_array( get_post_meta( (int) $row['post_id'], $original, true ), array( '', array() ), true ) ) {
				delete_post_meta( (int) $row['post_id'], $original );
				$database->run( 'UPDATE %i SET meta_key = %s WHERE meta_id = %d', $postmeta, $original, $row['meta_id'] );
				wp_cache_delete( (int) $row['post_id'], 'post_meta' );
			}
		}
	}
}
