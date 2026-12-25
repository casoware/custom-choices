<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

/**
 * Configured products of earlier orders that the shopper wants again and has not confirmed yet. They are not in the
 * cart: products, prices and choices can have changed since.
 *
 * The list is in the WooCommerce session and only names the orders. What was bought is read from the order each time,
 * for the shopper of the request. An `add` says in its request ID which entry it is about, whatever the shopper
 * changed on the way; the entry goes with it.
 *
 * @phpstan-type Reorder array{order: int, group: string, product: int, name: string}
 */
final readonly class Reorders {
	private const KEY = 'cwchoice_reorders';

	/** The session is read with every page. */
	private const MAX = 50;

	public function __construct( private EarlierBuilds $builds ) {}

	/**
	 * @param list<Reorder> $wanted   `product` and `name` are those of the main product at that time.
	 * @param bool          $is_alone Whether they take the place of what is there, as the order takes the place of the cart.
	 */
	public function add( array $wanted, bool $is_alone ): void {
		$all = $is_alone ? array() : $this->all();

		foreach ( $wanted as $reorder ) {
			$all[ self::id( $reorder ) ] = $reorder;
		}

		$this->store( array_slice( $all, -self::MAX, null, true ) );
	}

	/**
	 * @return array<string, Reorder> By ID, oldest first.
	 */
	public function all(): array {
		$stored = WC()->session->get( self::KEY );

		return is_array( $stored ) ? $stored : array();
	}

	/** What was bought. Null also when the entry is gone. */
	public function build( string $id ): ?EarlierBuild {
		$reorder = $this->all()[ $id ] ?? null;

		return null === $reorder ? null : $this->builds->find( $reorder['order'], $reorder['group'] );
	}

	public function drop( string $id ): void {
		$all = $this->all();

		if ( isset( $all[ $id ] ) ) {
			$this->store( array_diff_key( $all, array( $id => true ) ) );
		}
	}

	/** The start of the request ID of every `add` for an entry. The rest is a random text. */
	public static function prefix( string $id ): string {
		return "again-$id-";
	}

	/** An `add` was carried out. */
	public function settle( string $request_id ): void {
		if ( 1 === preg_match( '/^again-(r[0-9a-f]{12})-/', $request_id, $found ) ) {
			$this->drop( $found[1] );
		}
	}

	/**
	 * It starts with a letter, because PHP makes a number of an array key with nothing but digits.
	 *
	 * @param Reorder $reorder
	 */
	private static function id( array $reorder ): string {
		return 'r' . substr( hash( 'sha256', "{$reorder['order']} {$reorder['group']}" ), 0, 12 );
	}

	/**
	 * @param array<string, Reorder> $all
	 */
	private function store( array $all ): void {
		WC()->session->set( self::KEY, array() === $all ? null : $all );
	}
}
