<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\OtherOwners;
use Casoware\CustomChoices\Storage\Database;

/**
 * The plugin that charges for the dropdowns in `_product_addons`. It does so while its class exists, for the dropdowns
 * of a product itself and for the groups for many products that apply to it.
 */
final readonly class ActiveOwner implements OtherOwners {
	private const CLASS_NAME = 'WC_Product_Addons';

	private StoreReader $store;

	public function __construct( private Database $database ) {
		$this->store = new StoreReader( $database );
	}

	public function charging_for( array $product_ids ): array {
		return class_exists( self::CLASS_NAME ) ? $this->having_options( $product_ids ) : array();
	}

	/**
	 * Products with options that the plugin charges for whenever it is active.
	 *
	 * @param list<int> $product_ids
	 * @return list<int>
	 */
	public function having_options( array $product_ids ): array {
		$rows    = $this->store->rows( $product_ids, StoreReader::GROUPS, StoreReader::OPT_OUT );
		$own     = array_filter( $rows, static fn( array $of_product ): bool => array() !== StoreReader::filled( $of_product[ StoreReader::GROUPS ] ?? array() ) );
		$opt_out = array();

		foreach ( array_diff( $product_ids, array_keys( $own ) ) as $id ) {
			$opt_out[ $id ] = StoreReader::is_opt_out( $rows[ $id ][ StoreReader::OPT_OUT ] ?? array() );
		}

		$global = array() === $opt_out ? array() : array_filter( GlobalGroups::read( $this->database )->applying_to( $opt_out ) );

		return array_values( array_filter( $product_ids, static fn( int $id ): bool => isset( $own[ $id ] ) || isset( $global[ $id ] ) ) );
	}
}
