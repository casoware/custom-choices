<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use WP_Term;

/**
 * The screen "Custom Choices" below Casoware: the library of definitions and their editor. The script draws it and
 * gets everything from the REST routes, which check the capability again.
 */
final class LibraryPage {
	public const SLUG = 'casoware-custom-choices';

	/** Name of the screen, for those who add to it. */
	public const SCREEN = CasowareMenu::SLUG . '_page_' . self::SLUG;

	/** To write and publish definitions. */
	public const CAPABILITY = 'cwchoice_manage';

	private const HANDLE = 'cwchoice-editor';

	/** Name of the screen once it is in the menu. */
	private string $screen = '';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function add(): void {
		$this->screen = CasowareMenu::entry( __( 'Custom Choices', 'casoware-custom-choices' ), self::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	public function render(): void {
		printf(
			'<div class="wrap"><div id="cwchoice-editor"></div><noscript><div class="notice notice-error"><p>%s</p></div></noscript></div>',
			esc_html__( 'Custom Choices needs JavaScript. Please switch it on in your browser.', 'casoware-custom-choices' )
		);
	}

	public function enqueue( string $screen ): void {
		if ( '' === $this->screen || $screen !== $this->screen ) {
			return;
		}

		$asset      = require dirname( CWCHOICE_FILE ) . '/build/editor.asset.php';
		$can_upload = current_user_can( 'upload_files' );

		if ( $can_upload ) {
			wp_enqueue_media();
		}

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/editor.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::HANDLE, 'casoware-custom-choices' );
		wp_add_inline_script( self::HANDLE, 'window.cwchoiceEditor = ' . wp_json_encode( self::settings( $can_upload ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
		wp_enqueue_style( self::HANDLE, plugins_url( 'build/style-editor.css', CWCHOICE_FILE ), array( 'wp-components' ), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}

	/**
	 * What the script cannot find out by itself.
	 *
	 * @return array<string, mixed>
	 */
	private static function settings( bool $can_upload ): array {
		$roles = array();

		foreach ( wp_roles()->get_names() as $slug => $name ) {
			$roles[] = array(
				'slug' => (string) $slug,
				'name' => translate_user_role( $name ),
			);
		}

		$product_caps = get_post_type_object( 'product' )->cap;
		$tax_classes  = array();

		foreach ( wc_tax_enabled() ? wc_get_product_tax_class_options() : array() as $slug => $name ) {
			$tax_classes[] = array(
				'slug' => '' === $slug ? 'standard' : (string) $slug,
				'name' => $name,
			);
		}

		$shipping_classes = array_map(
			static fn( WP_Term $term ): array => array(
				'id'   => $term->term_id,
				'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
			),
			WC()->shipping()->get_shipping_classes()
		);

		return array(
			'restUrl'         => rest_url(),
			'nonce'           => wp_create_nonce( 'wp_rest' ),
			'adminUrl'        => admin_url(),
			'pageUrl'         => admin_url( 'admin.php?page=' . self::SLUG ),
			'importUrl'       => ImportPage::url(),
			'settingsUrl'     => SettingsPage::url(),
			// Empty for who may not open them.
			'pickListUrl'     => current_user_can( PickListPage::CAPABILITY ) ? PickListPage::url() : '',
			'decimals'        => wc_get_price_decimals(),
			'currency'        => array(
				'symbol'            => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'position'          => (string) get_option( 'woocommerce_currency_pos' ),
				'decimalSeparator'  => wc_get_price_decimal_separator(),
				'thousandSeparator' => wc_get_price_thousand_separator(),
			),
			'roles'           => $roles,
			// The language of the shop first; its texts are the ones in the document itself.
			'locales'         => array_values( array_unique( array( get_locale(), 'en_US', ...get_available_languages() ) ) ),
			'canUpload'       => $can_upload,
			'templates'       => array( 'fields', 'accessories', 'kit', 'box' ),
			'canCreate'       => current_user_can( $product_caps->create_posts ),
			'canPublish'      => current_user_can( $product_caps->publish_posts ),
			'taxClasses'      => $tax_classes,
			'shippingClasses' => $shipping_classes,
		);
	}
}
