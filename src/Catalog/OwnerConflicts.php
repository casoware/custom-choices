<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Storage\Database;

/**
 * Products with a definition in force for whose options another plugin charges as well. Publishing refuses that; it
 * comes about later, for example when somebody saves options in the other plugin, or switches it on. Whoever sells
 * asks each time. This is for the people who have to decide which of the two stays.
 */
final readonly class OwnerConflicts {
	/** IDs of the products that the log and the staff know about. */
	public const OPTION = 'cwchoice_owned_products';

	/** Products in the list. A group for many products can reach the whole store, and then says enough with these. */
	public const MOST = 50;

	private Targets $targets;

	private TargetsHosts $hosts;

	public function __construct( Database $database, private OtherOwners $owners ) {
		$this->targets = new Targets( $database );
		$this->hosts   = new TargetsHosts( $database );
	}

	/**
	 * Those of these products that have both. Without the other plugin it reads nothing.
	 *
	 * @param list<int> $product_ids No variations.
	 * @return array<int, bool> By product: true when nothing of it can be sold, false when it has variations for which
	 *                          no definition is meant.
	 */
	public function among( array $product_ids ): array {
		$ids   = array() === $product_ids ? array() : $this->owners->charging_for( $product_ids );
		$hosts = array();
		$found = array();

		if ( array() === $ids ) {
			return $found;
		}

		$variations = $this->hosts->variations( $ids );

		foreach ( $ids as $id ) {
			foreach ( $variations[ $id ] ?? array( null ) as $variation_id ) {
				$hosts[] = array( $id, $variation_id );
			}
		}

		foreach ( $this->targets->for_hosts( $hosts ) as $key => $definitions ) {
			$found[ $hosts[ $key ][0] ][] = array() !== $definitions && ! ( $definitions instanceof UnclearHost && $definitions->is_on_hold() );
		}

		return array_map( static fn( array $of_product ): bool => ! in_array( false, $of_product, true ), array_filter( $found, static fn( array $of_product ): bool => in_array( true, $of_product, true ) ) );
	}

	/**
	 * Products that were refused, or that a screen has found. Each is written to the log once, until it was solved.
	 *
	 * @param list<int> $product_ids
	 */
	public function note( array $product_ids ): void {
		$known = self::known();
		$new   = array_slice( array_values( array_diff( array_unique( $product_ids ), $known ) ), 0, max( 0, self::MOST - count( $known ) ) );

		if ( array() === $new ) {
			return;
		}

		self::remember( array( ...$known, ...$new ) );
		wc_get_logger()->critical(
			'Nobody can buy ' . implode( ', ', array_map( static fn( int $id ): string => "product $id", $new ) ) . ': a definition is in force, and another plugin charges for options, too. Import its dropdowns, remove them there, or exclude the product from the definition.',
			array( 'source' => 'casoware-custom-choices' )
		);
	}

	/**
	 * What staff have to look at: products that were noted, and these ones. What was solved in the meantime is
	 * forgotten.
	 *
	 * @param list<int> $product_ids Products that a screen shows.
	 * @return list<int>
	 */
	public function open( array $product_ids = array() ): array {
		$known = self::known();
		$open  = array_keys( $this->among( array_values( array_unique( array( ...$known, ...$product_ids ) ) ) ) );
		$still = array_values( array_intersect( $known, $open ) );

		if ( $still !== $known ) {
			self::remember( $still );
		}

		$this->note( $open );

		return $open;
	}

	/**
	 * Those that were noticed so far.
	 *
	 * @return list<int>
	 */
	public static function known(): array {
		$stored = get_option( self::OPTION );

		return is_array( $stored ) ? array_values( array_filter( $stored, is_int( ... ) ) ) : array();
	}

	/**
	 * @param list<int> $ids
	 */
	private static function remember( array $ids ): void {
		if ( array() === $ids ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $ids, false );
		}
	}
}
