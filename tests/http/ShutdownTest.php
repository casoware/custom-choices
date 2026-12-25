<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** The web server without the plugin, after a lockdown. */
final class ShutdownTest extends HttpTestCase {
	private const PLUGIN = 'casoware-custom-choices/casoware-custom-choices.php';

	public function test_no_component_is_for_sale_after_a_lockdown_and_the_deactivation(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$lockdown = new Lockdown( DefinitionStore::database() );
		$before   = array_column( $lockdown->report()->products, 'status', 'id' );
		$this->assertNotSame( array(), $before );
		$lockdown->lock();
		deactivate_plugins( self::PLUGIN );

		try {
			foreach ( array_keys( $before ) as $id ) {
				$parent  = (int) wp_get_post_parent_id( $id );
				$shopper = $this->shopper();
				$shopper->post( '/shop/', array( 'quantity' => 1 ) + ( $parent > 0 ? array( 'add-to-cart' => $parent, 'variation_id' => $id ) : array( 'add-to-cart' => $id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Two short ones.
				$shopper->store( 'POST', 'cart/add-item', array( 'id' => $id, 'quantity' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short one.
				$this->assertSame( array(), $shopper->store( 'GET', 'cart' )->json()['items'], "Product $id" );
			}

			// The shop itself goes on.
			$shopper = $this->shopper();
			$shopper->store( 'POST', 'cart/add-item', array( 'id' => 300, 'quantity' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A short one.
			$this->assertCount( 1, $shopper->store( 'GET', 'cart' )->json()['items'] );
		} finally {
			activate_plugin( self::PLUGIN );
			$lockdown->restore();
		}

		wp_cache_flush();
		$this->assertSame( $before, array_column( $lockdown->report()->products, 'status', 'id' ) );
	}
}
