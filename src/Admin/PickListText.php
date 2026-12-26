<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Fulfillment\Container;
use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\PickLine;
use Casoware\CustomChoices\Fulfillment\Units;
use Casoware\CustomChoices\Fulfillment\WorkOrderChange;
use Casoware\CustomChoices\Naming;

/** Words that the screen and the file of the pick list share. Not escaped. */
final class PickListText {
	/** What the line is for: the build, and the place in it. Empty for an ordinary item. */
	public static function purpose( OrderSheet $sheet, PickLine $line ): string {
		if ( '' === $line->build ) {
			return '';
		}

		$place = Group::HOST === $line->path ? __( 'Main product', 'casoware-custom-choices' ) : self::place( $line );
		$build = self::build( $sheet, $line->build );
		$host  = Group::HOST === $line->path ? '' : $line->host;

		return implode( ': ', array_filter( array( implode( ', ', array_filter( array( $build, $host ) ) ), $place ) ) );
	}

	/** Its label, without one the product. The role in the build follows when a merchant wrote one that says more. */
	public static function place( PickLine $line ): string {
		$name = '' === $line->label ? $line->name : $line->label;

		return '' === $line->role || Naming::is_made_up( $line->role ) || 0 === strcasecmp( $name, $line->role ) ? $name : "$name ($line->role)";
	}

	/** Tells the builds of an order apart. Empty when there is one. */
	public static function build( OrderSheet $sheet, string $id ): string {
		$position = array_search( $id, array_column( $sheet->builds, 'id' ), true );

		return false === $position || 1 === count( $sheet->builds ) ? '' : sprintf(
			/* translators: 1: position of a configured product in its order, 2: number of configured products in the order. */
			__( 'Build %1$d of %2$d', 'casoware-custom-choices' ),
			$position + 1,
			count( $sheet->builds )
		);
	}

	/** How it is supplied, and what the main product is packed in. */
	public static function supply( PickLine $line ): string {
		$is_shipped = '' !== $line->package;

		return match ( Fulfillment::tryFrom( $line->fulfillment ?? '' ) ) {
			Fulfillment::Installed => $is_shipped ? __( 'Installed in the main product', 'casoware-custom-choices' ) : __( 'Installed in the main product, not shipped', 'casoware-custom-choices' ),
			Fulfillment::Loose     => $is_shipped ? __( 'Supplied separately', 'casoware-custom-choices' ) : __( 'Supplied separately, not shipped', 'casoware-custom-choices' ),
			Fulfillment::Virtual   => __( 'Service', 'casoware-custom-choices' ),
			null                   => $is_shipped ? $line->fulfillment ?? self::container( $line->container ) : __( 'Not shipped', 'casoware-custom-choices' ),
		};
	}

	/** The container of a kit in the words of the order. Refunds do not change what it says. */
	private static function container( ?Container $container ): string {
		if ( null === $container ) {
			return '';
		}

		$count = $container->units;
		$facts = array( $container->shipping_class_name() );

		if ( null !== $container->size ) {
			/* translators: 1: length, 2: width, 3: height, each in millimeters. */
			array_unshift( $facts, sprintf( __( '%1$d × %2$d × %3$d mm', 'casoware-custom-choices' ), ...$container->size ) );
		}

		if ( null !== $container->grams ) {
			$weight = match ( true ) {
				/* translators: %s: weight of a container in grams. */
				1 === $count                      => sprintf( __( '%s g', 'casoware-custom-choices' ), number_format_i18n( $container->grams ) ),
				/* translators: %s: weight of each container in grams. */
				0 === $container->grams % $count  => sprintf( __( '%s g each', 'casoware-custom-choices' ), number_format_i18n( intdiv( $container->grams, $count ) ) ),
				/* translators: 1: weight in grams, 2: number of containers that weigh this together. */
				default                           => sprintf( __( '%1$s g for all %2$d', 'casoware-custom-choices' ), number_format_i18n( $container->grams ), $count ),
			};
			array_unshift( $facts, $weight );
		}

		$facts = implode( ', ', array_filter( $facts ) );

		/* translators: %s: weight, size and shipping class. */
		return '' === $facts ? __( 'Packed with everything that is installed', 'casoware-custom-choices' ) : sprintf( __( 'Packed with everything that is installed, as ordered: %s', 'casoware-custom-choices' ), $facts );
	}

	/** Name of the order. */
	public static function order( OrderSheet $sheet ): string {
		/* translators: %s: number of an order. */
		return sprintf( __( 'Order #%s', 'casoware-custom-choices' ), $sheet->number );
	}

	/** Which sheet this is of all that were printed for the order. */
	public static function revision( OrderSheet $sheet ): string {
		return null === $sheet->revision ? '' : sprintf(
			/* translators: %d: number of a revision of an order, from 1. */
			__( 'Order revision %d', 'casoware-custom-choices' ),
			$sheet->revision
		);
	}

	/**
	 * That a refund is open: the money may be gone, and the units are still on the list.
	 *
	 * @param string|null $build ID of the build that is asked about. Null for all of the order.
	 * @return list<string>
	 */
	public static function open_refunds( OrderSheet $sheet, ?string $build = null ): array {
		$texts = array();

		foreach ( $sheet->builds as $made ) {
			if ( in_array( $made->id, $sheet->open_refunds, true ) && in_array( $build, array( null, $made->id ), true ) ) {
				$texts[] = sprintf(
					/* translators: 1: name of a configured product, 2: number of an order. */
					__( 'A refund of %1$s is not finished, and the money may be paid back already. Look at order #%2$s before you go on.', 'casoware-custom-choices' ),
					implode( ', ', array_filter( array( $made->name, null === $build ? self::build( $sheet, $made->id ) : '' ) ) ),
					$sheet->number
				);
			}
		}

		// What it was for is not in the order any more.
		if ( null === $build && array() !== $sheet->lines && array() !== array_diff( $sheet->open_refunds, array_column( $sheet->builds, 'id' ) ) ) {
			/* translators: %s: number of an order. */
			$texts[] = sprintf( __( 'A refund in this order is not finished. Look at order #%s before you go on.', 'casoware-custom-choices' ), $sheet->number );
		}

		return $texts;
	}

	/** Whether an older sheet is out of date, or nobody knows. */
	public static function is_corrected( OrderSheet $sheet ): bool {
		return 1 !== $sheet->revision;
	}

	/**
	 * What is different from the sheets that were printed before. Empty for the first revision.
	 *
	 * @param string|null $build ID of the build whose changes are wanted. Null for all of the order.
	 * @return list<string> The first one says which sheet this one replaces.
	 */
	public static function correction( OrderSheet $sheet, ?string $build = null ): array {
		if ( null === $sheet->revision ) {
			return array( __( 'The order is being changed, or its revision could not be stored. Load this page again before you use the list.', 'casoware-custom-choices' ) );
		}

		if ( 1 === $sheet->revision ) {
			return array();
		}

		/* translators: %d: number of the revision before this one. */
		$texts = array( sprintf( __( 'Correction: replaces revision %d', 'casoware-custom-choices' ), $sheet->revision - 1 ) );
		$is_of = static fn( WorkOrderChange $change ): bool => null === $build || $change->build === $build;

		foreach ( $sheet->changes as $number => $changes ) {
			$own = array_map( static fn( WorkOrderChange $change ): string => self::change( $sheet, $change, null === $build ), array_values( array_filter( $changes, $is_of ) ) );

			if ( $number === $sheet->revision ) {
				array_push( $texts, ...( array() === $own ? array( __( 'Nothing is different in this build.', 'casoware-custom-choices' ) ) : $own ) );
			} elseif ( array() !== $own ) {
				/* translators: 1: number of a revision, 2: list of what was changed. */
				$texts[] = sprintf( __( 'Changed before, with revision %1$d: %2$s', 'casoware-custom-choices' ), $number, implode( '; ', $own ) );
			}
		}

		return $texts;
	}

	/** Whether the build has the same product in another place, so that its name does not say which one is meant. */
	private static function has_twin( OrderSheet $sheet, WorkOrderChange $change ): bool {
		$parts = array_merge( array(), ...array_column( $sheet->builds, 'parts' ), ...$sheet->changes );

		return array() !== array_filter( $parts, static fn( PickLine|WorkOrderChange $part ): bool => $part->build === $change->build && $part->path !== $change->path && $part->name === $change->name );
	}

	private static function change( OrderSheet $sheet, WorkOrderChange $change, bool $names_build ): string {
		$facts = implode( ', ', array_filter( array( self::has_twin( $sheet, $change ) ? $change->label : '', $change->sku ) ) );
		$name  = '' === $facts ? $change->name : "$change->name ($facts)";
		$for   = $names_build ? implode( ', ', array_filter( array( self::build( $sheet, $change->build ), $change->host ) ) ) : '';
		$text  = match ( true ) {
			/* translators: 1: name of a product, 2: number of units. */
			0 === $change->from           => sprintf( __( 'Added: %1$s × %2$s', 'casoware-custom-choices' ), $name, Units::text( $change->to ) ),
			/* translators: 1: name of a product, 2: number of units. */
			0 === $change->to             => sprintf( __( 'Taken off: %1$s × %2$s', 'casoware-custom-choices' ), $name, Units::text( $change->from ) ),
			/* translators: %s: name of a product. */
			$change->from === $change->to => sprintf( __( 'Same units, other details: %s', 'casoware-custom-choices' ), $name ),
			/* translators: 1: number of units now, 2: number of units before, 3: name of a product. */
			default                       => sprintf( __( 'Now %1$s instead of %2$s: %3$s', 'casoware-custom-choices' ), Units::text( $change->to ), Units::text( $change->from ), $name ),
		};

		/* translators: 1: what was changed about a part, 2: the configured product that it belongs to. */
		return '' === $for ? $text : sprintf( __( '%1$s, for %2$s', 'casoware-custom-choices' ), $text, $for );
	}
}
