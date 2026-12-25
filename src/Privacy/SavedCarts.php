<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Privacy;

use Casoware\CustomChoices\Cart\GroupGraph;
use WC_Session_Handler;

/**
 * The configured products in the cart that WooCommerce keeps for a customer with an account: in the session, and as
 * the saved cart of the account. The session of a guest belongs to a cookie and not to an address; it ends after two
 * days.
 */
final class SavedCarts {
	/** Key of our part of a cart row, and what our keys in a session start with. */
	private const ROW    = 'cwchoice';
	private const PREFIX = 'cwchoice_';

	/**
	 * What is in the carts, in the words of the definitions: a cart has the answers without their labels.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function export( int $user_id ): array {
		$data = array();

		foreach ( GroupGraph::read( array_filter( array( ...self::rows( self::saved( $user_id ) ), ...self::rows( self::session( $user_id ) ) ), self::is_ours( ... ) ) ) as $group ) {
			$selection = json_decode( $group->selection, true );
			$answers   = self::answers( is_array( $selection ) ? $selection : array() );

			if ( array() !== $answers ) {
				$data[] = array(
					'group_id'    => 'cwchoice_carts',
					'group_label' => __( 'Choices of products in the cart', 'casoware-custom-choices' ),
					'item_id'     => "cwchoice-cart-$group->id",
					'data'        => $answers,
				);
			}
		}

		return $data;
	}

	/** @return bool Whether there was anything. */
	public function erase( int $user_id ): bool {
		$saved   = self::saved( $user_id );
		$rows    = self::rows( $saved );
		$others  = array_filter( $rows, static fn( mixed $row ): bool => ! self::is_ours( $row ) );
		$session = self::session( $user_id );
		$is_used = array() !== array_filter( self::rows( $session ), self::is_ours( ... ) ) || array() !== array_filter( array_keys( $session ), static fn( int|string $key ): bool => str_starts_with( (string) $key, self::PREFIX ) );

		if ( count( $others ) < count( $rows ) ) {
			update_user_meta( $user_id, self::key(), array( 'cart' => $others ) + $saved );
		}

		// Everything in a session depends on the cart, down to its totals. The other products are in the saved cart.
		if ( $is_used ) {
			( new WC_Session_Handler() )->delete_session( (string) $user_id );
		}

		return $is_used || count( $others ) < count( $rows );
	}

	/**
	 * @param array<string, mixed> $selection
	 * @return list<array{name: string, value: string}>
	 */
	private static function answers( array $selection ): array {
		$found = array();

		foreach ( array(
			'' => $selection,
			...array_column( (array) ( $selection['choices'] ?? array() ), null, 'path' ),
		) as $path => $part ) {
			foreach ( (array) ( $part['answers'] ?? array() ) as $node => $answer ) {
				$found[] = array(
					'name'  => ltrim( "$path/$node", '/' ),
					'value' => esc_html( is_bool( $answer ) ? ( $answer ? __( 'Yes', 'casoware-custom-choices' ) : __( 'No', 'casoware-custom-choices' ) ) : implode( ', ', array_filter( (array) $answer, is_string( ... ) ) ) ),
				);
			}
		}

		return $found;
	}

	/**
	 * @param array<array-key, mixed> $stored
	 * @return array<array-key, mixed>
	 */
	private static function rows( array $stored ): array {
		$rows = maybe_unserialize( $stored['cart'] ?? null );

		return is_array( $rows ) ? $rows : array();
	}

	private static function is_ours( mixed $row ): bool {
		return is_array( $row ) && array_key_exists( self::ROW, $row );
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private static function saved( int $user_id ): array {
		$saved = get_user_meta( $user_id, self::key(), true );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * @return array<array-key, mixed>
	 */
	private static function session( int $user_id ): array {
		$session = ( new WC_Session_Handler() )->get_session( (string) $user_id, array() );

		return is_array( $session ) ? $session : array();
	}

	/** User metadata of WooCommerce. */
	private static function key(): string {
		return '_woocommerce_persistent_cart_' . get_current_blog_id();
	}
}
