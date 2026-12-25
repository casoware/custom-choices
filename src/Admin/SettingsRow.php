<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Diagnostics\ShutdownReport;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\StorageFailure;

/** The row of this plugin on the Plugins screen: links, and what happens when it is deactivated. */
final readonly class SettingsRow {
	private const DOCS = 'https://casoware.github.io/custom-choices/';

	public function __construct( private Database $database ) {}

	public function register(): void {
		$plugin = plugin_basename( CWCHOICE_FILE );

		add_filter( "plugin_action_links_$plugin", array( $this, 'add_settings' ) );
		add_filter( 'plugin_row_meta', array( $this, 'add_docs' ), 10, 2 );
		add_action( "after_plugin_row_$plugin", array( $this, 'warn' ) );
	}

	public function add_settings( mixed $links ): mixed {
		return is_array( $links ) && current_user_can( LibraryPage::CAPABILITY )
			? array( 'settings' => sprintf( '<a href="%s">%s</a>', esc_url( SettingsPage::url() ), esc_html__( 'Settings', 'casoware-custom-choices' ) ) ) + $links
			: $links;
	}

	public function add_docs( mixed $links, mixed $plugin ): mixed {
		if ( is_array( $links ) && plugin_basename( CWCHOICE_FILE ) === $plugin ) {
			$links[] = sprintf( '<a href="%s" aria-label="%s">%s</a>', esc_url( self::DOCS ), esc_attr__( 'Documentation of Casoware Custom Choices', 'casoware-custom-choices' ), esc_html__( 'Docs', 'casoware-custom-choices' ) );
		}

		return $links;
	}

	/** Below the row, for whoever may deactivate the plugin there. */
	public function warn(): void {
		if ( ! current_user_can( 'deactivate_plugin', plugin_basename( CWCHOICE_FILE ) ) ) {
			return;
		}

		$sites = array();
		$look  = function () use ( &$sites ): void {
			try {
				$report = ShutdownReport::make( $this->database );
			} catch ( StorageFailure ) {
				return; // A site of the network that has no shop yet.
			}

			if ( ! $report->is_harmless() ) {
				$sites[] = array( is_network_admin() ? get_bloginfo( 'name' ) : '', $report->sentences(), SettingsPage::url( SettingsPage::SHUTDOWN ) );
			}
		};

		if ( is_network_admin() ) {
			Database::on_every_site( $look );
		} else {
			$look();
		}

		if ( array() === $sites ) {
			return;
		}

		echo '<tr class="plugin-update-tr active"><td colspan="4" class="plugin-update colspanchange"><div class="notice inline notice-warning notice-alt">';

		foreach ( $sites as list( $name, $sentences, $url ) ) {
			printf(
				'<p><strong>%s</strong> %s <a href="%s">%s</a></p>',
				esc_html( '' === $name ? __( 'Before you deactivate the plugin:', 'casoware-custom-choices' ) : "$name:" ),
				esc_html( implode( ' ', $sentences ) ),
				esc_url( $url ),
				esc_html__( 'Prepare it', 'casoware-custom-choices' )
			);
		}

		echo '</div></td></tr>';
	}
}
