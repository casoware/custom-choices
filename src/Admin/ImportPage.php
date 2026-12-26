<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Import\Importer;

/**
 * The screen on which dropdowns that products keep in `_product_addons` are imported. It is reached from the library
 * and has no entry of its own in the menu. PHP draws it; the script only helps with finding products.
 */
final class ImportPage {
	public const SLUG = 'casoware-custom-choices-import';

	private const HANDLE = 'cwchoice-import';

	/** Name of the screen once it is registered. */
	private string $screen = '';

	private readonly ImportActions $actions;

	private readonly ImportList $list;

	private readonly ImportHost $host;

	private readonly ImportMany $many;

	public function __construct( Importer $importer ) {
		$this->actions = new ImportActions( $importer );
		$this->list    = new ImportList( $importer );
		$this->host    = new ImportHost( $importer );
		$this->many    = new ImportMany( $importer );
	}

	public function register(): void {
		$this->actions->register();
		add_action( 'admin_menu', array( $this, 'add' ), 100 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function add(): void {
		$this->screen = CasowareMenu::hidden( __( 'Import dropdowns', 'casoware-custom-choices' ), LibraryPage::CAPABILITY, self::SLUG, array( $this, 'render' ) );
	}

	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- Only shows it.
		$host_id = absint( $_GET['host'] ?? 0 );
		$page    = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$asks    = sanitize_key( $_GET['ask'] ?? '' );
		// phpcs:enable

		echo '<div class="wrap cwchoice-import">';

		if ( $host_id > 0 ) {
			$this->host->render( $host_id );
		} elseif ( in_array( $asks, ImportMany::SWITCHING, true ) ) {
			$this->many->render( $asks, $page );
		} else {
			$this->list->render( $page );
		}

		echo '</div>';
	}

	public function enqueue(): void {
		if ( ! $this->is_open() ) {
			return;
		}

		$asset = require dirname( CWCHOICE_FILE ) . '/build/import.asset.php';

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/import.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_add_inline_script(
			self::HANDLE,
			'window.cwchoiceImport = ' . wp_json_encode(
				array(
					'searchUrl' => rest_url( 'casoware-custom-choices/v1/products/search' ),
					'nonce'     => wp_create_nonce( 'wp_rest' ),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
		wp_enqueue_style( self::HANDLE, plugins_url( 'build/style-import.css', CWCHOICE_FILE ), array(), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}

	/** Address of the list, or of one product. */
	public static function url( int $host_id = 0, int $page = 1 ): string {
		return add_query_arg(
			array_filter(
				array(
					'page'  => self::SLUG,
					'host'  => $host_id,
					'paged' => $page > 1 ? $page : 0,
				)
			),
			admin_url( 'admin.php' )
		);
	}

	private function is_open(): bool {
		return '' !== $this->screen && get_current_screen()?->id === $this->screen;
	}
}
