<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use WP_Post;
use WP_Screen;

/**
 * The tab "Choices" in the product data of WooCommerce: where the product is sold, which definitions it has, and where
 * it is used as a part. The script draws the lists and gets them from the REST routes, which check the capability again.
 */
final class ProductTab {
	private const HANDLE = 'cwchoice-product';

	/** Between the variations and "Advanced". */
	private const PRIORITY = 65;

	public function __construct( private readonly ProductUses $uses ) {}

	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * @param array<string, array<string, mixed>> $tabs
	 * @return array<string, array<string, mixed>>
	 */
	public function add( array $tabs ): array {
		return $tabs + array(
			'cwchoice' => array(
				'label'    => __( 'Choices', 'casoware-custom-choices' ),
				'target'   => 'cwchoice-product-data',
				'class'    => array( 'show_if_simple', 'show_if_variable' ),
				'priority' => self::PRIORITY,
			),
		);
	}

	public function render(): void {
		$post = get_post();

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		echo '<div id="cwchoice-product-data" class="panel woocommerce_options_panel hidden"><div class="options_group">';
		ProductModes::render( $post->ID );
		echo '</div>';

		if ( ! current_user_can( LibraryPage::CAPABILITY ) ) {
			echo '</div>';
			return;
		}

		if ( 'auto-draft' === $post->post_status ) {
			printf( '<p class="cwchoice-empty">%s</p>', esc_html__( 'Save the product first. Then you can add fields, accessories and kits here.', 'casoware-custom-choices' ) );
		} else {
			echo '<div id="cwchoice-product-panel"></div>';
		}

		echo '</div>';
	}

	public function enqueue( string $hook ): void {
		$screen = get_current_screen();
		$post   = get_post();

		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! $screen instanceof WP_Screen || 'product' !== $screen->id || ! $post instanceof WP_Post ) {
			return;
		}

		$asset = require dirname( CWCHOICE_FILE ) . '/build/product-panel.asset.php';

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/product-panel.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( self::HANDLE, 'casoware-custom-choices' );
		wp_add_inline_script(
			self::HANDLE,
			'window.cwchoiceProduct = ' . wp_json_encode(
				array(
					'productId' => $post->ID,
					'pageUrl'   => admin_url( 'admin.php?page=' . LibraryPage::SLUG ),
					'uses'      => $this->uses->in_force( $post->ID ),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
		wp_enqueue_style( self::HANDLE, plugins_url( 'build/style-product-panel.css', CWCHOICE_FILE ), array(), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}
}
