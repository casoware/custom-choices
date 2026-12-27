<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\AnswerText;
use WC_Meta_Data;
use WC_Order_Item;

/**
 * The public answers about an item as ordinary metadata of it, question => answer, for other systems that read orders
 * line by line. People read them from the snapshot, see OrderView, and what is stored here is not listed again.
 *
 * The item also says which entries these are. Their words can differ from those of the snapshot, because `Yes` and a
 * price are written in the language and format of the moment, and another extension can have an entry with the same name.
 */
final class LineAnswers {
	/** Metadata of an item: a hash of the name and text of each entry. */
	public const KEY = '_cwchoice_answers';

	/** What the database has room for in the name of an entry. */
	private const LONGEST_NAME = 255;

	/**
	 * The item is stored together with its order.
	 *
	 * @param list<array<string, mixed>> $answers Public ones, see Group::answers().
	 */
	public static function write( WC_Order_Item $item, array $answers ): void {
		$marks = array();

		foreach ( $answers as $answer ) {
			$name = self::trimmed( (string) $answer['label'] );
			$text = self::trimmed( AnswerText::of( array( 'labels' => array_map( self::trimmed( ... ), $answer['labels'] ) ) + $answer, get_woocommerce_currency(), null ) );

			// WooCommerce keeps names with an underscore to itself.
			if ( '' === $text || '' === $name || str_starts_with( $name, '_' ) || mb_strlen( $name ) > self::LONGEST_NAME ) {
				continue;
			}

			$item->add_meta_data( $name, $text );
			$marks[] = self::mark( $name, $text );
		}

		if ( array() !== $marks ) {
			$item->update_meta_data( self::KEY, $marks );
		}
	}

	/**
	 * The entries that were written here, each once. One that somebody changed since is not among them.
	 *
	 * @return list<WC_Meta_Data>
	 */
	public static function of( WC_Order_Item $item ): array {
		$marks = $item->get_meta( self::KEY );
		$marks = is_array( $marks ) ? $marks : array();
		$own   = array();

		foreach ( array() === $marks ? array() : $item->get_meta_data() as $entry ) {
			// As it is stored: some versions of WooCommerce decode it when they show it.
			$stored = $entry->get_data();
			$index  = is_string( $stored['value'] ) ? array_search( self::mark( (string) $stored['key'], $stored['value'] ), $marks, true ) : false;

			if ( false !== $index ) {
				$own[] = $entry;
				unset( $marks[ $index ] );
			}
		}

		return $own;
	}

	/** A program compares it, and `None ` with a space that nobody sees would be another answer than `None`. */
	private static function trimmed( string $text ): string {
		// Zero-width characters are not white space for a regular expression, so they are named.
		return (string) preg_replace( '/^[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]+|[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]+$/uD', '', $text );
	}

	private static function mark( string $name, string $text ): string {
		return md5( "$name\0$text" );
	}
}
