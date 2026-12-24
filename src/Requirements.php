<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

/**
 * WooCommerce presence and version. Nothing that needs WooCommerce starts unless both pass.
 */
final class Requirements {
	public const MINIMUM_WOOCOMMERCE = '11.3';

	public static function woocommerce_version(): ?string {
		return defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : null;
	}

	public static function is_met( ?string $version ): bool {
		return null !== $version && version_compare( $version, self::MINIMUM_WOOCOMMERCE, '>=' );
	}

	/**
	 * Explain why the plugin did not start.
	 *
	 * @param string|null $version WooCommerce version at the time the notice is shown. A supported
	 *                             version here means that WooCommerce loaded after the plugin started.
	 */
	public static function message( ?string $version ): string {
		if ( null === $version ) {
			return sprintf(
				/* translators: %s: required WooCommerce version. */
				__( 'Casoware Custom Choices is inactive because WooCommerce is not running. Install and activate WooCommerce %s or newer.', 'casoware-custom-choices' ),
				self::MINIMUM_WOOCOMMERCE
			);
		}

		if ( ! self::is_met( $version ) ) {
			return sprintf(
				/* translators: 1: required WooCommerce version, 2: active WooCommerce version. */
				__( 'Casoware Custom Choices is inactive because it needs WooCommerce %1$s or newer and version %2$s is active. Update WooCommerce.', 'casoware-custom-choices' ),
				self::MINIMUM_WOOCOMMERCE,
				$version
			);
		}

		return __( 'Casoware Custom Choices is inactive because WooCommerce loaded too late. Activate WooCommerce as a regular plugin and remove any code that loads it after plugins have started.', 'casoware-custom-choices' );
	}

	public static function render_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html( self::message( self::woocommerce_version() ) )
		);
	}
}
