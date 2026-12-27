<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\StoreApi;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupCart;
use Casoware\CustomChoices\Cart\Operations;

/**
 * The groups of the cart in the Store API: what a response says about them, and the operations on them.
 */
final readonly class CartExtension {
	private const NAMESPACE = 'casoware-custom-choices';

	public function __construct(
		private Operations $operations,
		private GroupCart $groups,
	) {}

	public function register(): void {
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->extend();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( $this, 'extend' ) );
		}

		add_filter( 'woocommerce_store_api_cart_item_parent_item_key', array( $this, 'parent_key' ), 10, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'is_quantity_editable' ), 10, 3 );
	}

	public function extend(): void {
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE,
				'callback'  => array( $this, 'operate' ),
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'data_callback'   => array( $this, 'cart_data' ),
				'schema_callback' => array( self::class, 'cart_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartItemSchema::IDENTIFIER,
				'namespace'       => self::NAMESPACE,
				'data_callback'   => array( $this, 'item_data' ),
				'schema_callback' => array( self::class, 'item_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * `cart/extensions`. WooCommerce has checked the nonce or the cart token.
	 *
	 * @param array<mixed> $data
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When nothing was done.
	 */
	public function operate( array $data ): void {
		$outcome = $this->operations->run( $data );

		if ( ! $outcome->is_done() ) {
			throw $outcome->rejection->denial();
		}
	}

	/**
	 * @return array{groups: list<array<string, mixed>>}
	 */
	public function cart_data(): array {
		return array( 'groups' => array_values( array_map( self::describe( ... ), $this->groups->groups() ) ) );
	}

	/**
	 * @param array<string, mixed> $row Of the cart.
	 * @return array<string, mixed> Empty for an ordinary row.
	 */
	public function item_data( array $row ): array {
		$group = $this->group_of( $row );

		if ( null === $group ) {
			return array();
		}

		$path  = $group->paths[ $row['key'] ];
		$place = $group->shown_in( $path );

		return array(
			'groupId'     => $group->id,
			'path'        => $path,
			'role'        => $group->role( $path ),
			'fulfillment' => $row['cwchoice']['fulfillment'] ?? null,
			'removable'   => $group->can_remove( $path ),
			'answers'     => $group->answers( $path ),
			// Its amounts are in that row, too, see Storefront\ShownCart.
			'shownIn'     => null === $place ? null : (string) array_search( $place, $group->paths, true ),
		);
	}

	/**
	 * @param mixed                $key  What another extension said.
	 * @param array<string, mixed> $row  Of the cart.
	 */
	public function parent_key( mixed $key, array $row ): mixed {
		$group = $this->group_of( $row );

		return null === $group || null === $group->host_key || $row['key'] === $group->host_key ? $key : $group->host_key;
	}

	/**
	 * @param mixed                     $is_editable
	 * @param mixed                     $product     Of the row.
	 * @param array<string, mixed>|null $row         Null for a product outside the cart.
	 */
	public function is_quantity_editable( mixed $is_editable, mixed $product, ?array $row = null ): mixed {
		$group = null === $row ? null : $this->group_of( $row );

		return null === $group ? $is_editable : $is_editable && $group->can_count( $group->paths[ $row['key'] ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function cart_schema(): array {
		return array(
			'groups' => self::property( 'Configured products in the cart. Each is one host row and the rows that belong to it.', 'array' ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function item_schema(): array {
		return array(
			'groupId'     => self::property( 'ID of the configured product that the row belongs to.', array( 'string', 'null' ) ),
			'path'        => self::property( 'Place of the row in the configured product.', array( 'string', 'null' ) ),
			'role'        => self::property( 'What the row is in the configured product.', array( 'string', 'null' ) ),
			'fulfillment' => self::property( 'Whether the item is installed, loose or virtual.', array( 'string', 'null' ) ),
			'removable'   => self::property( 'Whether the shopper can take the row out of the cart. For the main product, everything goes with it.', array( 'boolean', 'null' ) ),
			'answers'     => self::property( 'Answers of the shopper that belong to the row, without private ones.', array( 'array', 'null' ) ),
			'shownIn'     => self::property( 'Key of the row that shows this one as a choice and has its amounts. Do not show this row. Null for a row of its own.', array( 'string', 'null' ) ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function describe( Group $group ): array {
		$host   = null === $group->host_key ? null : WC()->cart->get_cart_item( $group->host_key );
		$offer  = $group->assessment?->offer;
		$reason = $group->assessment?->reason;

		return array(
			'id'         => $group->id,
			'version'    => $group->version,
			// By this a client finds out what became of a request without an answer.
			'requestId'  => $group->request,
			'title'      => null === $host ? '' : $host['data']->get_name(),
			'hostKey'    => $group->host_key,
			'keys'       => array_map( strval( ... ), array_keys( $group->paths ) ),
			'state'      => $group->state()->value,
			'issues'     => $reason?->details() ?? array(),
			'subtotal'   => $group->subtotal(),
			'operations' => $group->operations(),
			// What an `accept` agrees to.
			'offer'      => ! in_array( 'accept', $group->operations(), true ) || null === $offer?->plan ? null : array(
				'subtotal'         => $offer->plan->subtotal,
				'quoteFingerprint' => $offer->plan->quote_fingerprint,
			),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function group_of( array $row ): ?Group {
		if ( ! isset( $row['cwchoice'], $row['key'] ) ) {
			return null;
		}

		foreach ( $this->groups->groups() as $group ) {
			if ( isset( $group->paths[ $row['key'] ] ) ) {
				return $group;
			}
		}

		return null;
	}

	/**
	 * @param string|list<string> $type
	 * @return array<string, mixed>
	 */
	private static function property( string $description, string|array $type ): array {
		return array(
			'description' => $description,
			'type'        => $type,
			'context'     => array( 'view', 'edit' ),
			'readonly'    => true,
		);
	}
}
