<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\StoreApi;

use WC_Order_Item;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Gives the items of an order in the Store API the links that they have on the order pages.
 *
 * WooCommerce asks `woocommerce_order_item_permalink` on its pages and in emails, but not in this route. The answer of
 * the route is the only place where the link can be changed.
 */
final class OrderLinks {
	private const ROUTE = '#^/wc/store(?:/v1)?/order/[0-9]+$#i';

	public function register(): void {
		add_filter( 'rest_request_after_callbacks', array( $this, 'apply' ), 10, 3 );
	}

	/**
	 * @param mixed $response Of the route, before it is sent.
	 */
	public function apply( mixed $response, mixed $handler, WP_REST_Request $request ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		$data = $response instanceof WP_REST_Response && 1 === preg_match( self::ROUTE, $request->get_route() ) ? $response->get_data() : null;

		if ( ! is_array( $data ) || ! is_array( $data['items'] ?? null ) ) {
			return $response;
		}

		$order = wc_get_order( absint( $request['id'] ) );

		foreach ( $data['items'] as $index => $item ) {
			$line = false === $order || ! is_array( $item ) ? false : $order->get_item( absint( $item['id'] ?? 0 ) );

			if ( $line instanceof WC_Order_Item && '' !== (string) ( $item['permalink'] ?? '' ) ) {
				$data['items'][ $index ]['permalink'] = apply_filters( 'woocommerce_order_item_permalink', $item['permalink'], $line, $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As the templates of WooCommerce ask.
			}
		}

		$response->set_data( $data );

		return $response;
	}
}
