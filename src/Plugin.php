<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

/**
 * The one place that creates and connects the objects of the plugin.
 */
final class Plugin {
	private const CAPABILITIES = array( 'cwchoice_manage', 'cwchoice_fulfill' );

	private const ROLES = array( 'administrator', 'shop_manager' );

	public static function boot(): void {
		// An activation request includes the plugin after plugins_loaded has already run.
		if ( did_action( 'plugins_loaded' ) ) {
			self::start();
			return;
		}

		add_action( 'plugins_loaded', array( self::class, 'start' ), 20 );
	}

	public static function start(): void {
		if ( ! Requirements::is_met( Requirements::woocommerce_version() ) ) {
			add_action( 'admin_notices', array( Requirements::class, 'render_notice' ) );
		}
	}

	public static function activate(): void {
		foreach ( self::ROLES as $role_name ) {
			$role = get_role( $role_name );

			if ( null === $role ) {
				continue;
			}

			foreach ( self::CAPABILITIES as $capability ) {
				$role->add_cap( $capability );
			}
		}
	}
}
