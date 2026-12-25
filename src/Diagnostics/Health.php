<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Diagnostics;

use Casoware\CustomChoices\Catalog\BrokenDefinitions;
use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Catalog\OwnerConflicts;
use Casoware\CustomChoices\Settings;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Storage\Migrator;
use Casoware\CustomChoices\Storage\References;

/** Whether the plugin can do its work. It looks and changes nothing. */
final readonly class Health {
	/** Checks that take a moment on a store with many definitions. */
	public const SLOW = array( 'index', 'products' );

	public function __construct(
		private Migrator $migrator,
		private References $references,
		private Definitions $definitions,
		private BrokenDefinitions $broken,
		private Lockdown $lockdown,
	) {}

	/**
	 * @return list<string>
	 */
	public static function names(): array {
		return array( 'tables', 'cleanup', 'sales', 'owners', ...self::SLOW );
	}

	public function check( string $name ): Finding {
		return match ( $name ) {
			'tables'  => $this->tables(),
			'cleanup' => $this->cleanup(),
			'sales'   => $this->sales(),
			'owners'  => $this->owners(),
			'index'   => $this->index(),
			default   => $this->products(),
		};
	}

	private function tables(): Finding {
		$missing = $this->migrator->missing();
		$lost    = Definitions::were_published() ? array_keys( $this->references->lost() ) : array();

		if ( $this->migrator->is_current() && array() === $missing && array() !== $lost ) {
			return new Finding( 'tables', Finding::CRITICAL, __( 'Definitions that were in force are missing in the database', 'casoware-custom-choices' ), __( 'Their products cannot be bought. A notice in the administration names them, and says how to restore the definitions or to give them up.', 'casoware-custom-choices' ), $lost );
		}

		return $this->migrator->is_current() && array() === $missing
			? new Finding( 'tables', Finding::GOOD, __( 'The tables for configured products are up to date', 'casoware-custom-choices' ), __( 'Definitions, their revisions and the index are stored in tables of their own.', 'casoware-custom-choices' ) )
			: new Finding( 'tables', Finding::CRITICAL, __( 'The tables for configured products are missing or not up to date', 'casoware-custom-choices' ), __( 'Products with choices cannot be bought until this is solved. Other products are sold as usual. The log of WooCommerce says why the database refused the change. Deactivating and activating the plugin tries it again.', 'casoware-custom-choices' ), $missing );
	}

	private function cleanup(): Finding {
		return Maintenance::is_scheduled()
			? new Finding( 'cleanup', Finding::GOOD, __( 'The daily cleanup for configured products is planned', 'casoware-custom-choices' ), __( 'It removes expired records and compares the index with the definitions.', 'casoware-custom-choices' ) )
			: new Finding( 'cleanup', Finding::RECOMMENDED, __( 'The daily cleanup for configured products is not planned', 'casoware-custom-choices' ), __( 'Expired records stay, and private answers are not removed after the time in the settings. Deactivate and activate the plugin to plan it again.', 'casoware-custom-choices' ) );
	}

	/** States that somebody has set on purpose and may have forgotten. */
	private function sales(): Finding {
		$locked = $this->lockdown->count_locked();
		$texts  = array();

		if ( Settings::load()->is_paused ) {
			$texts[] = __( 'New configurations are paused, so shoppers cannot buy products with required choices. The settings of the plugin end the pause.', 'casoware-custom-choices' );
		}

		if ( $locked > 0 ) {
			/* translators: %s: number of products. */
			$texts[] = sprintf( _n( '%s product is off sale because of a lockdown. The settings of the plugin put it back.', '%s products are off sale because of a lockdown. The settings of the plugin put them back.', $locked, 'casoware-custom-choices' ), number_format_i18n( $locked ) );
		}

		return array() === $texts
			? new Finding( 'sales', Finding::GOOD, __( 'Products with choices are on sale', 'casoware-custom-choices' ), __( 'Neither a pause nor a lockdown is in force.', 'casoware-custom-choices' ) )
			: new Finding( 'sales', Finding::RECOMMENDED, __( 'Products with choices are not fully on sale', 'casoware-custom-choices' ), implode( ' ', $texts ) );
	}

	private function owners(): Finding {
		$ids = OwnerConflicts::known();

		return array() === $ids
			? new Finding( 'owners', Finding::GOOD, __( 'Only one plugin charges for the options of each product', 'casoware-custom-choices' ), __( 'A product for whose options two plugins charge is not sold.', 'casoware-custom-choices' ) )
			: new Finding( 'owners', Finding::CRITICAL, __( 'Another plugin charges for options of products that have choices', 'casoware-custom-choices' ), __( 'These products cannot be bought. Remove the options in the other plugin, or take the product out of the definition. The product screen says more.', 'casoware-custom-choices' ), array_map( strval( ... ), $ids ) );
	}

	private function index(): Finding {
		$outdated = array();
		$damaged  = array();
		$after    = 0;

		do {
			$report   = $this->references->check( $after );
			$outdated = array( ...$outdated, ...$report->outdated );
			$damaged  = array( ...$damaged, ...$report->damaged );
			$after    = $report->next;
		} while ( null !== $after );

		return match ( true ) {
			array() !== $damaged  => new Finding( 'index', Finding::CRITICAL, __( 'Published definitions are damaged', 'casoware-custom-choices' ), __( 'Their products cannot be bought. Publish these definitions again, or go back to an older revision.', 'casoware-custom-choices' ), $damaged ),
			array() !== $outdated => new Finding( 'index', Finding::RECOMMENDED, __( 'The index of the definitions is not up to date', 'casoware-custom-choices' ), __( 'The daily cleanup builds it again. The command "wp casoware-custom-choices index rebuild" does it now.', 'casoware-custom-choices' ), $outdated ),
			default               => new Finding( 'index', Finding::GOOD, __( 'The index of the definitions is up to date', 'casoware-custom-choices' ), __( 'It tells for which products a definition is.', 'casoware-custom-choices' ) ),
		};
	}

	private function products(): Finding {
		$broken = array();

		foreach ( array_chunk( array_column( $this->definitions->with_status( DefinitionStatus::Published ), 'key' ), BrokenDefinitions::MOST ) as $keys ) {
			$broken = array( ...$broken, ...array_column( $this->broken->among( $keys ), 'key' ) );
		}

		return array() === $broken
			? new Finding( 'products', Finding::GOOD, __( 'The products of all published definitions fit', 'casoware-custom-choices' ), __( 'Every product behind a choice exists, may be a component, and has a SKU and a price.', 'casoware-custom-choices' ) )
			: new Finding( 'products', Finding::CRITICAL, __( 'Published definitions offer products that do not fit any more', 'casoware-custom-choices' ), __( 'Shoppers cannot buy these choices. Open the definition to see which product has to be corrected.', 'casoware-custom-choices' ), $broken );
	}
}
