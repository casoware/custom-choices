<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use WP_Comment;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * REST routes that find one product without a query. For the public they answer as if a closed product did not exist.
 *
 * Shopper lists are here as well: WooCommerce has no other place to refuse what a shopper puts on one.
 */
final readonly class RestGate {
	/** Routes with one object, and the error that WordPress or WooCommerce gives for one that does not exist. */
	private const SINGLE = array(
		'#^/wc/store(?:/v1)?/products/[0-9]+$#i' => array( 'woocommerce_rest_product_invalid_id', 'Invalid product ID.' ),
		'#^/wc/store(?:/v1)?/products/[^/]+$#i'  => array( 'woocommerce_rest_product_invalid_slug', 'Invalid product slug.' ),
		'#^/wp/v2/product/[0-9]+$#i'             => array( 'rest_post_invalid_id', 'Invalid post ID.' ),
		'#^/wp/v2/comments/[0-9]+$#i'            => array( 'rest_comment_invalid_id', 'Invalid comment ID.' ),
	);

	private const LISTS     = '#^/wc/store(?:/v1)?/shopper-lists(?:/|$)#i';
	private const LIST_ITEM = '#^/wc/store(?:/v1)?/shopper-lists/[^/]+/items$#i';

	public function __construct( private PurchaseGuard $guard ) {}

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_list_item' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'answer' ), 10, 3 );
	}

	/**
	 * @param mixed $response Null, or what another extension decided.
	 */
	public function refuse_list_item( mixed $response, mixed $handler, WP_REST_Request $request ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( null !== $response || 'POST' !== $request->get_method() || 1 !== preg_match( self::LIST_ITEM, $request->get_route() ) ) {
			return $response;
		}

		$denial = $this->guard->refuse_product( self::list_item( $request ) );

		return null === $denial ? null : new WP_Error( $denial->getErrorCode(), $denial->getMessage(), array( 'status' => $denial->getCode() ) + $denial->getAdditionalData() );
	}

	/**
	 * @param mixed $response Of the route, before it is sent.
	 */
	public function answer( mixed $response, mixed $handler, WP_REST_Request $request ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( ! $response instanceof WP_REST_Response || $response->is_error() ) {
			return $response;
		}

		$route = $request->get_route();

		if ( 1 === preg_match( self::LISTS, $route ) ) {
			$response->set_data( self::without_links( $response->get_data() ) );
			return $response;
		}

		foreach ( self::SINGLE as $pattern => list( $code, $message ) ) {
			if ( 1 === preg_match( $pattern, $route ) ) {
				return SalesPolicy::is_hidden( self::subject( $request, $response ) ) ? new WP_Error( $code, $message, array( 'status' => 404 ) ) : $response;
			}
		}

		return $response;
	}

	/** The product that a response is about; 0 without one. */
	private static function subject( WP_REST_Request $request, WP_REST_Response $response ): int {
		$data = $response->get_data();
		$id   = (int) ( $request['id'] ?? ( is_array( $data ) ? $data['id'] ?? 0 : 0 ) );

		if ( ! str_contains( strtolower( $request->get_route() ), '/comments/' ) ) {
			return $id;
		}

		$comment = get_comment( $id );

		return $comment instanceof WP_Comment ? (int) $comment->comment_post_ID : 0;
	}

	/** What a shopper wants to keep: a product, or a row of the cart. WooCommerce loads the cart in the same way. */
	private static function list_item( WP_REST_Request $request ): int {
		$key = $request['cart_item_key'];

		if ( ! is_string( $key ) || '' === $key ) {
			return absint( $request['product_id'] );
		}

		if ( 0 === did_action( 'woocommerce_load_cart_from_session' ) || null === WC()->cart ) {
			wc_load_cart();
		}

		$row = WC()->cart->get_cart()[ $key ] ?? array();

		return absint( $row['variation_id'] ?? 0 ) > 0 ? absint( $row['variation_id'] ) : absint( $row['product_id'] ?? 0 );
	}

	/**
	 * A closed product that was put on a list before it was closed stays there without a link.
	 *
	 * @param mixed $data Of any depth.
	 */
	private static function without_links( mixed $data ): mixed {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		if ( isset( $data['id'], $data['permalink'] ) && is_int( $data['id'] ) && SalesPolicy::is_closed( $data['id'] ) ) {
			$data['permalink'] = null;
		}

		return array_map( self::without_links( ... ), $data );
	}
}
