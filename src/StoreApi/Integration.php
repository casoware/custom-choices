<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\StoreApi;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;
use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use Closure;

/**
 * The script and the styles of groups in the Cart and Checkout blocks. What the script says about a row it reads from
 * the data of CartExtension.
 */
final readonly class Integration implements IntegrationInterface {
	private const NAME   = 'casoware-custom-choices';
	private const HANDLE = 'cwchoice-cart';

	/**
	 * @param Closure(): bool $may_have_groups Whether a cart of this store can have groups. The page does not know: the
	 *                                         cart can get its first one while the page is open.
	 */
	public function __construct( private Closure $may_have_groups ) {}

	public function register(): void {
		foreach ( array( 'cart', 'checkout' ) as $block ) {
			add_action( "woocommerce_blocks_{$block}_block_registration", array( $this, 'join' ) );
			add_action( "woocommerce_blocks_enqueue_{$block}_block_scripts_after", array( $this, 'enqueue_style' ) );
		}
	}

	public function join( IntegrationRegistry $registry ): void {
		if ( ( $this->may_have_groups )() ) {
			$registry->register( $this );
		}
	}

	public function get_name(): string {
		return self::NAME;
	}

	public function initialize(): void {
		$asset = require dirname( CWCHOICE_FILE ) . '/build/cart.asset.php';

		wp_register_script( self::HANDLE, plugins_url( 'build/cart.js', CWCHOICE_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_register_style( self::HANDLE, plugins_url( 'build/style-cart.css', CWCHOICE_FILE ), array(), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
	}

	public function enqueue_style(): void {
		if ( ( $this->may_have_groups )() ) {
			wp_enqueue_style( self::HANDLE );
		}
	}

	/**
	 * @return list<string>
	 */
	public function get_script_handles(): array {
		return array( self::HANDLE );
	}

	/**
	 * @return list<string>
	 */
	public function get_editor_script_handles(): array {
		return array();
	}

	/**
	 * What the script says.
	 *
	 * @return array<string, string>
	 */
	public function get_script_data(): array {
		return array(
			/* translators: %s: name of a product. */
			'removed'  => __( '"%s" was removed from your cart.', 'casoware-custom-choices' ),
			'undo'     => __( 'Undo?', 'casoware-custom-choices' ),
			'updated'  => __( 'Your cart was updated.', 'casoware-custom-choices' ),
			'restored' => __( 'It is back in your cart.', 'casoware-custom-choices' ),
		);
	}
}
