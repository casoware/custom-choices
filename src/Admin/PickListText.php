<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\PickLine;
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

	/** How it is supplied. */
	public static function supply( PickLine $line ): string {
		return match ( Fulfillment::tryFrom( $line->fulfillment ?? '' ) ) {
			Fulfillment::Installed => __( 'Installed in the main product', 'casoware-custom-choices' ),
			Fulfillment::Loose     => __( 'Supplied separately', 'casoware-custom-choices' ),
			Fulfillment::Virtual   => __( 'Service', 'casoware-custom-choices' ),
			null                   => $line->fulfillment ?? '',
		};
	}

	/** Name of the order. */
	public static function order( OrderSheet $sheet ): string {
		/* translators: %s: number of an order. */
		return sprintf( __( 'Order #%s', 'casoware-custom-choices' ), $sheet->number );
	}
}
