<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices;

use Casoware\CustomChoices\Storage\Database;

/** What people read in place of an identifier. One that the plugin made up says nothing to them and is not shown. */
final class Naming {
	/** The role that the import gives to the product of the first dropdown that has one. */
	public const IMPORTED_ROLE = 'part';

	/**
	 * Whether a role or an ID was made up by the plugin and not written by a merchant. The editor, and a copy of a
	 * definition in the same way, write `b_` and 12 characters for a role (`n_`, `o_`, `r_` and `d_` for other IDs);
	 * the import writes 11 characters, and one word for the first role of a product.
	 */
	public static function is_made_up( string $id ): bool {
		return self::IMPORTED_ROLE === $id || 1 === preg_match( '/^[bdnor]_[0-9a-z]{11,12}$/D', $id );
	}

	/** Name of a definition: its title, without one the ID that a merchant gave it. */
	public static function definition( string $title, string $id ): string {
		if ( '' !== $title ) {
			return $title;
		}

		return self::is_made_up( $id ) ? __( '(no title)', 'casoware-custom-choices' ) : $id;
	}

	/** The same for who has only the ID. */
	public static function definition_of( string $id ): string {
		return self::definition( self::title( $id ), $id );
	}

	/**
	 * The revisions that an order was bought from, such as `cable@7+d_x@1`, by the titles that the definitions have
	 * now. A definition without a title, or a deleted one, leaves the number of the revision.
	 */
	public static function revisions( string $revisions ): string {
		$names = array();

		foreach ( array_filter( explode( '+', $revisions ) ) as $key ) {
			list( $id, $revision ) = array_pad( explode( '@', $key, 2 ), 2, '' );
			$title                 = self::title( $id );
			/* translators: %s: number of a revision. */
			$number  = sprintf( __( 'revision %s', 'casoware-custom-choices' ), $revision );
			$names[] = '' === $title ? $number : sprintf(
				/* translators: 1: title of a definition, 2: its revision, such as "revision 2". */
				__( '%1$s, %2$s', 'casoware-custom-choices' ),
				$title,
				$number
			);
		}

		return implode( '; ', $names );
	}

	private static function title( string $id ): string {
		$database = new Database( $GLOBALS['wpdb'] );
		$row      = $database->rows( 'SELECT title FROM %i WHERE definition_key = %s', Database::table( 'definitions' ), $id )[0] ?? array();

		return (string) ( $row['title'] ?? '' );
	}
}
