<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Catalog\OpenProduct;
use Casoware\CustomChoices\Diagnostics\ShutdownReport;
use Casoware\CustomChoices\Fulfillment\OrderStatuses;
use Casoware\CustomChoices\Settings;
use Casoware\CustomChoices\Storage\Database;
use WC_Log_Levels;

/**
 * The settings of the whole plugin, and what to do before it is switched off. It is reached from the library and from
 * the Plugins screen, and has no entry of its own in the menu.
 */
final class SettingsPage {
	public const SLUG = 'casoware-custom-choices-settings';

	/** Where the products are that a lockdown takes off sale. */
	public const SHUTDOWN = 'cwchoice-shutdown';

	/** Name of the screen once it is registered. */
	private string $screen = '';

	public function __construct( private readonly Database $database ) {}

	public function register(): void {
		( new SettingsActions( new Lockdown( $this->database ) ) )->register();
		add_action( 'admin_menu', array( $this, 'add' ), 100 );
		add_action( 'admin_head', array( $this, 'hide_entry' ) );
		add_filter( 'submenu_file', array( $this, 'mark_library' ) );
	}

	public static function url( string $part = '' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . ( '' === $part ? '' : "#$part" ) );
	}

	public function add(): void {
		$title        = __( 'Settings of Custom Choices', 'casoware-custom-choices' );
		$this->screen = (string) add_submenu_page( 'woocommerce', $title, $title, LibraryPage::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	/** WordPress knows the screen by now. The menu has one entry for everything of this plugin. */
	public function hide_entry(): void {
		remove_submenu_page( 'woocommerce', self::SLUG );
	}

	public function mark_library( mixed $file ): mixed {
		return '' !== $this->screen && get_current_screen()?->id === $this->screen ? LibraryPage::SLUG : $file;
	}

	public function render(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'Settings of Custom Choices', 'casoware-custom-choices' ) . '</h1>';
		printf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'admin.php?page=' . LibraryPage::SLUG ) ), esc_html__( 'Back to all choices', 'casoware-custom-choices' ) );
		SettingsActions::message();
		self::form( Settings::load() );
		$this->shutdown();
		echo '</div>';
	}

	private static function form( Settings $settings ): void {
		SettingsActions::open( 'save' );
		echo '<table class="form-table" role="presentation"><tbody>';

		self::row(
			__( 'Pause', 'casoware-custom-choices' ),
			self::checkbox( 'paused', $settings->is_paused, __( 'Accept no new configured products', 'casoware-custom-choices' ) ),
			__( 'Carts and orders go on as before. Products with required choices cannot be bought meanwhile. Those with optional choices are sold without them.', 'casoware-custom-choices' )
		);

		$statuses = '';

		foreach ( OrderStatuses::all() as $status => $name ) {
			$statuses .= self::checkbox( 'statuses[]', in_array( $status, OrderStatuses::chosen(), true ), $name, $status ) . '<br>';
		}

		self::row(
			__( 'Pick lists', 'casoware-custom-choices' ),
			$statuses,
			__( 'Orders with these statuses are on the pick lists and build sheets. Without any, those that are processing or completed.', 'casoware-custom-choices' )
		);

		$levels = '';

		foreach ( array(
			WC_Log_Levels::ERROR   => __( 'Errors', 'casoware-custom-choices' ),
			WC_Log_Levels::WARNING => __( 'Errors and warnings', 'casoware-custom-choices' ),
			WC_Log_Levels::INFO    => __( 'Everything, also refused changes of carts', 'casoware-custom-choices' ),
		) as $level => $label ) {
			$levels .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $level ), selected( $settings->log_level, $level, false ), esc_html( $label ) );
		}

		self::row(
			'<label for="cwchoice-log">' . esc_html__( 'Log', 'casoware-custom-choices' ) . '</label>',
			"<select name=\"log\" id=\"cwchoice-log\">$levels</select>",
			__( 'Under WooCommerce, Status, Logs, with the source casoware-custom-choices. It never contains what shoppers entered.', 'casoware-custom-choices' )
		);

		self::row(
			'<label for="cwchoice-days">' . esc_html__( 'Private answers', 'casoware-custom-choices' ) . '</label>',
			sprintf(
				/* translators: %s: a field for a number. */
				esc_html__( 'Remove them from finished orders that are older than %s days', 'casoware-custom-choices' ),
				sprintf( '<input type="number" class="small-text" name="days" id="cwchoice-days" min="1" max="%d" step="1" value="%s">', Settings::MAX_DAYS, esc_attr( (string) $settings->keep_private_days ) )
			),
			__( 'Empty keeps them as long as the order. Amounts and items always stay. When WooCommerce removes the personal data of an order, the private answers go with it.', 'casoware-custom-choices' )
		);

		self::row(
			__( 'Deletion', 'casoware-custom-choices' ),
			self::checkbox( 'delete', $settings->deletes_on_uninstall, __( 'Delete the configuration when the plugin is deleted', 'casoware-custom-choices' ) ),
			__( 'This removes all definitions, their revisions and these settings. Orders and products keep everything.', 'casoware-custom-choices' )
		);

		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}

	/**
	 * @param string $title Text or markup of a label.
	 * @param string $field Escaped markup.
	 */
	private static function row( string $title, string $field, string $help ): void {
		$allowed = array(
			'br'     => array(),
			'label'  => array( 'for' => true ),
			'select' => array(
				'name' => true,
				'id'   => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
			'input'  => array_fill_keys( array( 'type', 'class', 'name', 'id', 'min', 'max', 'step', 'value', 'checked' ), true ),
		);

		printf( '<tr><th scope="row">%s</th><td>%s<p class="description">%s</p></td></tr>', wp_kses( $title, $allowed ), wp_kses( $field, $allowed ), esc_html( $help ) );
	}

	private static function checkbox( string $name, bool $is_checked, string $label, string $value = '1' ): string {
		return sprintf( '<label><input type="checkbox" name="%s" value="%s"%s> %s</label>', esc_attr( $name ), esc_attr( $value ), checked( $is_checked, true, false ), esc_html( $label ) );
	}

	/** What happens without the plugin, and the way to prevent the worst of it. */
	private function shutdown(): void {
		$report = ShutdownReport::make( $this->database );

		printf( '<h2 id="%s">%s</h2>', esc_attr( self::SHUTDOWN ), esc_html__( 'Before you deactivate the plugin', 'casoware-custom-choices' ) );

		if ( $report->is_harmless() ) {
			echo '<p>' . esc_html__( 'Nothing in the shop changes when you deactivate it now.', 'casoware-custom-choices' ) . '</p>';
		} else {
			echo '<ul class="ul-disc">';

			foreach ( $report->sentences() as $sentence ) {
				echo '<li>' . esc_html( $sentence ) . '</li>';
			}

			echo '</ul>';
		}

		if ( $report->products->open > 0 ) {
			self::products( $report->products->products, $report->products->open );
			echo '<p>' . esc_html__( 'Taking them off sale makes drafts of these products and disables these variations. Every configured product that contains one of them cannot be bought from then on, so do it right before you deactivate the plugin.', 'casoware-custom-choices' ) . '</p>';
			self::button( 'lock', __( 'Take these products off sale', 'casoware-custom-choices' ) );
		}

		if ( $report->products->locked > 0 ) {
			/* translators: %s: number of products and variations. */
			echo '<p>' . esc_html( sprintf( _n( '%s product was taken off sale here.', '%s products were taken off sale here.', $report->products->locked, 'casoware-custom-choices' ), number_format_i18n( $report->products->locked ) ) ) . '</p>';
			self::button( 'restore', __( 'Give them back the status that they had', 'casoware-custom-choices' ) );
		}
	}

	/**
	 * @param list<OpenProduct> $products
	 */
	private static function products( array $products, int $total ): void {
		echo '<details><summary>' . esc_html__( 'Show the products', 'casoware-custom-choices' ) . '</summary><ul class="ul-disc">';

		foreach ( $products as $product ) {
			echo '<li>' . esc_html( "#$product->id $product->name" . ( '' === $product->sku ? '' : " ($product->sku)" ) ) . '</li>';
		}

		if ( $total > count( $products ) ) {
			/* translators: %s: number of products. */
			echo '<li>' . esc_html( sprintf( __( 'and %s more', 'casoware-custom-choices' ), number_format_i18n( $total - count( $products ) ) ) ) . '</li>';
		}

		echo '</ul></details>';
	}

	private static function button( string $operation, string $label ): void {
		if ( ! Lockdown::is_allowed() ) {
			echo '<p>' . esc_html__( 'You need the right to publish and edit all products to do that.', 'casoware-custom-choices' ) . '</p>';
			return;
		}

		SettingsActions::open( $operation );
		submit_button( $label, 'secondary', "submit-$operation", false );
		echo '</form>';
	}
}
