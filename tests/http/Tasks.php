<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Catalog\CheckProgress;
use Casoware\CustomChoices\Catalog\Operation;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Migrator;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Schema;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\StoreCatalog;
use Casoware\CustomChoices\Tests\Support\Visit;
use Throwable;
use wpdb;

/** What a Worker can do. Each method runs in a process of its own. */
final class Tasks {
	private const PLUGIN = 'casoware-custom-choices/casoware-custom-choices.php';

	/** Publish a draft: the new revision, or the reason of the refusal. */
	public static function publish( string $key, int $lock_version, ?int $expected_revision ): int|string {
		try {
			return (int) DefinitionStore::open()->publish( $key, $lock_version, $expected_revision )->published_revision;
		} catch ( Refused $refused ) {
			return $refused->error->value;
		}
	}

	/**
	 * Go on with an operation as a tab does, with a request that is one step long at a time.
	 *
	 * @param string    $kind      `publish`, `rollback` or `resume`.
	 * @param list<mixed> $arguments Of that method of Operation.
	 * @param int       $steps     Answers after which the tab is closed.
	 * @return list<int|string> How many products were checked, for each answer, and in the end the state of the definition or
	 *                          the reason of the refusal.
	 */
	public static function publish_in_steps( string $kind, array $arguments, int $steps = 100 ): array {
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$database  = DefinitionStore::database();
		$publisher = new Publisher( $database, DefinitionStore::open(), new PublicationCheck( $database, new SnapshotBuilder( $database ), LiveCart::quotes(), new ActiveOwner( $database ) ), 0.0 );
		$seen      = array();

		try {
			for ( $step = 0; $step < $steps; $step++ ) {
				wp_cache_flush();
				$result = $publisher->step( Operation::{$kind}( ...$arguments ) );
				$seen[] = $result instanceof CheckProgress ? $result->checked : "{$result->status->value} {$result->published_revision}";

				if ( ! $result instanceof CheckProgress ) {
					break;
				}
			}
		} catch ( Refused $refused ) {
			$seen[] = $refused->error->value;
		} catch ( InvalidInput | UnfitProducts $refused ) {
			$seen[] = $refused->issues[0]->error->value ?? 'unfit';
		}

		return $seen;
	}

	/**
	 * Do the same and die at a statement that writes and contains this text. See die_before().
	 *
	 * @param list<mixed> $arguments
	 */
	public static function publish_in_steps_and_die( string $kind, array $arguments, string $text, bool $after ): void {
		self::die_before( $text, $after );
		self::publish_in_steps( $kind, $arguments );
	}

	/** Read a number from a file, wait, and write the next one. Only a lease keeps two processes from reading the same. */
	public static function count( string $file, int $rounds ): string {
		$leases = new Leases();

		try {
			for ( $round = 0; $round < $rounds; $round++ ) {
				$leases->hold(
					'counter',
					10,
					20,
					static function () use ( $file ): void {
						$number = (int) file_get_contents( $file );
						usleep( 5000 );
						file_put_contents( $file, (string) ( $number + 1 ) );
					}
				);
			}
		} catch ( Refused $refused ) {
			return $refused->error->value;
		}

		return 'done';
	}

	/** Try to take one lease once: whether it worked. The lease is not released. */
	public static function take( string $name, int $seconds, int $wait ): bool {
		return null !== ( new Leases() )->acquire( $name, $seconds, $wait );
	}

	/** Take a lease and die. */
	public static function take_and_die( string $name, int $seconds ): void {
		( new Leases() )->acquire( $name, $seconds );
		self::die();
	}

	/**
	 * Put the site back to an older version, start the migration, and die when a statement contains this text.
	 *
	 * @param list<string> $missing Tables that the older version did not have.
	 */
	public static function migrate_and_die( int $version, array $missing, string $text ): void {
		foreach ( $missing as $table ) {
			$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DROP TABLE %i', Database::table( $table ) ) );
		}

		update_option( Migrator::OPTION, (string) $version );
		self::die_before( $text );
		( new Migrator( DefinitionStore::database(), new Leases() ) )->migrate();
	}

	/**
	 * Delete the plugin as WordPress does, except for its files.
	 *
	 * @return array<string, mixed> See state().
	 */
	public static function uninstall( bool $network_wide = false ): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		deactivate_plugins( self::PLUGIN, false, $network_wide );
		$cleanup = as_has_scheduled_action( 'cwchoice_cleanup' );
		uninstall_plugin( self::PLUGIN );

		return array( 'cleanup' => $cleanup ) + self::state();
	}

	/**
	 * What the plugin has on the current site.
	 *
	 * @return array{tables: list<string>, version: mixed, settings: mixed, capabilities: list<string>}
	 */
	public static function state(): array {
		$capable = array();

		foreach ( wp_roles()->role_objects as $name => $role ) {
			if ( $role->has_cap( 'cwchoice_manage' ) || $role->has_cap( 'cwchoice_fulfill' ) ) {
				$capable[] = $name;
			}
		}

		return array(
			'tables'       => self::tables(),
			'version'      => get_option( Migrator::OPTION ),
			'settings'     => get_option( 'cwchoice_settings' ),
			'capabilities' => $capable,
		);
	}

	/**
	 * The state of a site, read from the main site, where the plugin is not active any more.
	 *
	 * @return array<string, mixed>
	 */
	public static function state_of( int $site_id ): array {
		switch_to_blog( $site_id );

		return self::state();
	}

	/** Turn the single store into a network with WordPress' own installer; wp-config.php stays as it is. */
	public static function create_network(): bool {
		define( 'WP_INSTALLING_NETWORK', true );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		require_once ABSPATH . 'wp-admin/includes/network.php';

		foreach ( $GLOBALS['wpdb']->tables( 'ms_global' ) as $table => $name ) {
			$GLOBALS['wpdb']->$table = $name;
		}

		install_network();

		return true === populate_network( 1, 'shop.test', 'admin@shop.test', 'Network', '/', false );
	}

	/** Activate WooCommerce and the plugin for the network, and add a site. */
	public static function add_site( string $path ): int {
		update_site_option( 'active_sitewide_plugins', array_fill_keys( array( 'woocommerce/woocommerce.php', self::PLUGIN ), time() ) );
		$site_id = wp_insert_site(
			array(
				'domain'  => 'shop.test',
				'path'    => $path,
				'title'   => $path,
				'user_id' => 1,
			)
		);

		return is_int( $site_id ) ? $site_id : 0;
	}

	/**
	 * Delete a site and return the tables that the plugin had there and still has.
	 *
	 * @return list<string>
	 */
	public static function delete_site( int $site_id ): array {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_delete_site( $site_id );

		return array_values( array_filter( $GLOBALS['wpdb']->get_col( 'SHOW TABLES' ), static fn( string $table ): bool => str_contains( $table, "_{$site_id}_cwchoice_" ) ) );
	}

	/** Put a selection into the cart of a user: the ID of the group. */
	public static function add_group( string $login, string $request_id, string $selection ): string {
		Visit::start( $login );

		return LiveCart::add( $selection, $request_id )->id;
	}

	/** Do the same and die when the session is about to be stored. */
	public static function add_group_and_die( string $login, string $request_id, string $selection ): void {
		Visit::start( $login );
		self::die_before( 'woocommerce_sessions' );
		LiveCart::add( $selection, $request_id );
	}

	/** Replace a group: `done`, or the reason of the refusal. */
	public static function replace_group( string $login, string $group_id, int $version, string $selection ): string {
		Visit::start( $login );
		$outcome = LiveCart::groups()->replace( wp_generate_uuid4(), $group_id, $version, $selection, LiveCart::fingerprint( $selection, $group_id ) );

		return null === $outcome->rejection ? 'done' : $outcome->rejection->code();
	}

	/**
	 * What a new request finds in the cart of a user.
	 *
	 * @return array{groups: array<string, array{version: int, state: string, answers: mixed}>, rows: array<string, list<array{string, int, float|int, int}>>}
	 */
	public static function read_cart( string $login ): array {
		Visit::start( $login );

		return array(
			'groups' => array_map(
				static fn( Group $group ): array => array(
					'version' => $group->version,
					'state'   => $group->state()->value,
					'answers' => json_decode( $group->selection, true )['answers'],
				),
				LiveCart::groups()->groups()
			),
			'rows'   => LiveCart::rows(),
		);
	}

	/** Activate an imported product, or roll it back: `true`, `false`, or the reason of the refusal. */
	public static function switch_import( string $way, int $host_id ): bool|string {
		wp_set_current_user( (int) username_exists( 'manager' ) );

		try {
			return 'activate' === $way ? ImportStore::open()->activate( $host_id, true ) : ImportStore::open()->roll_back( $host_id, true );
		} catch ( ImportRefused $refused ) {
			return $refused->problems[0]->reason;
		}
	}

	/**
	 * Do the same and die at a statement that writes and contains this text.
	 *
	 * @param bool $after Whether that statement is still carried out.
	 */
	public static function switch_import_and_die( string $way, int $host_id, string $text, bool $after ): void {
		self::die_before( $text, $after );
		self::switch_import( $way, $host_id );
	}

	/**
	 * Take a row, wait for the other process to take the other one, and then want that as well. The database ends the
	 * transaction of one of the two.
	 *
	 * @param string $folder Where both leave notes.
	 * @param bool   $aloud  Whether the statement throws. Those of WordPress fail in silence.
	 * @return array{thrown: string|null, second: string|null, end: string|null, next: bool} What the inner call threw, what
	 *         the write after it threw, how the outermost call ended, and whether the next transaction works.
	 */
	public static function deadlock( string $folder, string $own, string $other, bool $aloud ): array {
		$database = DefinitionStore::database();
		$seen     = array_fill_keys( array( 'thrown', 'second', 'end' ), null );
		$table    = Database::store_table( 'options' );
		$write    = static fn( string $name ): int => $database->run( "UPDATE %i SET option_value = CONCAT( option_value, 'x' ) WHERE option_name = %s", $table, $name );
		$GLOBALS['wpdb']->suppress_errors();

		try {
			$database->atomically(
				static function () use ( $database, $folder, $own, $other, $aloud, $write, $table, &$seen ): void {
					$write( "cwchoice_test_before_$own" );

					try {
						$database->atomically(
							static function () use ( $folder, $own, $other, $aloud, $write, $table ): void {
								$write( "cwchoice_test_$own" );
								touch( "$folder/$own" );
								self::wait_for( "$folder/$other" );

								if ( $aloud ) {
									$write( "cwchoice_test_$other" );
								} else {
									$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET option_value = CONCAT( option_value, 'x' ) WHERE option_name = %s", $table, "cwchoice_test_$other" ) );
								}
							}
						);
					} catch ( Throwable $error ) {
						$seen['thrown'] = $error->getMessage();
					}

					try {
						$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET option_value = CONCAT( option_value, 'x' ) WHERE option_name = %s", $table, "cwchoice_test_after_$own" ) );
					} catch ( Throwable $error ) {
						$seen['second'] = $error->getMessage();
					}
				}
			);
		} catch ( Throwable $error ) {
			$seen['end'] = $error->getMessage();
		}

		return $seen + array( 'next' => 1 === $database->atomically( static fn(): int => $write( "cwchoice_test_next_$own" ) ) );
	}

	/**
	 * Get in the way of a publication: hold the place of its revision, and then want a row that the switch has.
	 *
	 * @param string $file Appears when the place is taken.
	 */
	public static function block_revision( string $file, int $definition_id, int $revision, int $host_id ): bool {
		$connection = $GLOBALS['wpdb'];
		$connection->suppress_errors();
		$connection->query( 'START TRANSACTION' );

		// The database ends the transaction that has changed less, which must not be this one.
		for ( $i = 0; $i < 200; $i++ ) {
			$connection->insert(
				$connection->options,
				array(
					'option_name'  => "cwchoice_test_ballast_$i",
					'option_value' => '1',
				)
			);
		}

		$connection->query( $connection->prepare( "INSERT INTO %i (definition_id, revision, document, schema_version, content_hash, author, created_at) VALUES (%d, %d, '{}', 1, REPEAT('0', 64), 1, NOW())", Database::table( 'revisions' ), $definition_id, $revision ) );
		touch( $file );

		// Until the switch has its rows. A connection of its own does not keep the row when it is free.
		$observer = self::connect();
		$observer->suppress_errors();

		for ( $i = 0; $i < 10000 && '' === $observer->last_error; $i++ ) {
			usleep( 1000 );
			$observer->query( $observer->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = %s FOR UPDATE NOWAIT', $connection->postmeta, $host_id, ImportStore::LEGACY ) );
		}

		$is_through = 1 === $connection->query( $connection->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = %s FOR UPDATE', $connection->postmeta, $host_id, ImportStore::LEGACY ) );
		$connection->query( 'ROLLBACK' );

		return $is_through;
	}

	/** Switch a product after something else has got in the way: how it ended. */
	public static function switch_import_after( string $file, string $way, int $host_id ): bool|string {
		self::wait_for( $file );
		$GLOBALS['wpdb']->suppress_errors();

		try {
			return self::switch_import( $way, $host_id );
		} catch ( Throwable $error ) {
			return $error->getMessage();
		}
	}

	/** Another connection to the database of the store. */
	public static function connect(): wpdb {
		$own = array_map( static fn( string $name ): string => (string) $GLOBALS['wpdb']->__get( $name ), array( 'dbuser', 'dbpassword', 'dbname', 'dbhost' ) );
		$new = new wpdb( ...$own );
		$new->set_prefix( $GLOBALS['wpdb']->prefix );

		return $new;
	}

	private static function wait_for( string $file ): void {
		$patience = 10000;

		while ( ! file_exists( $file ) && $patience-- > 0 ) {
			usleep( 1000 );
			clearstatcache();
		}
	}

	/**
	 * Change products as the merchant does in another request, so that nothing else tells the next one about it.
	 *
	 * @param array<int, array<string, mixed>> $patches Like the `catalogPatch` of a vector.
	 */
	public static function patch_catalog( array $patches ): bool {
		StoreCatalog::patch( $patches );

		return true;
	}

	/** Change a product as the administration does. */
	public static function change_product( int $id, string $price, int $stock, string $sku ): bool {
		$product = wc_get_product( $id );
		$product->set_regular_price( $price );
		$product->set_sale_price( '' );
		$product->set_stock_quantity( $stock );
		$product->set_sku( $sku );

		return $id === $product->save();
	}

	/**
	 * Look for a product as a command of WP-CLI does, which works without a user.
	 *
	 * @return array{bool, bool} Whether a query and the Store API have it.
	 */
	public static function find_product_in_wp_cli( int $id ): array {
		define( 'WP_CLI', true );

		return array(
			in_array(
				$id,
				wc_get_products(
					array(
						'limit'  => -1,
						'return' => 'ids',
					)
				),
				true
			),
			200 === rest_do_request( "/wc/store/v1/products/$id" )->get_status(),
		);
	}

	public static function create_definition( string $fixture ): int {
		return DefinitionStore::publish( $fixture )->id;
	}

	public static function set_settings( mixed $settings ): bool {
		return update_option( 'cwchoice_settings', $settings );
	}

	/**
	 * @return list<string> Those of Schema::TABLES that exist.
	 */
	public static function tables(): array {
		$existing = $GLOBALS['wpdb']->get_col( 'SHOW TABLES' );

		return array_values( array_filter( Schema::TABLES, static fn( string $table ): bool => in_array( Database::table( $table ), $existing, true ) ) );
	}

	/** Die when a statement that writes contains this text, or at the one after it. */
	private static function die_before( string $text, bool $after = false ): void {
		$is_next = false;

		add_filter(
			'query',
			static function ( string $query ) use ( $text, $after, &$is_next ): string {
				$is_met = ! str_starts_with( ltrim( $query ), 'SELECT' ) && str_contains( $query, $text );

				if ( $is_next || ( $is_met && ! $after ) ) {
					self::die();
				}

				$is_next = $is_met;

				return $query;
			}
		);
	}

	private static function die(): never {
		posix_kill( (int) getmypid(), 9 );
		exit;
	}
}
