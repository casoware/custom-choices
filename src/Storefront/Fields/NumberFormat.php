<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront\Fields;

/**
 * Numbers as people write them in this shop. The text of a field is read once, here or in numbers.ts; everything after
 * that works with decimals that have a point.
 */
final readonly class NumberFormat {
	public string $decimal;
	public string $group;

	/**
	 * @param string $group Between thousands; empty for none.
	 */
	public function __construct( string $decimal = '.', string $group = ',' ) {
		$this->decimal = $decimal;
		$this->group   = $group === $decimal ? '' : $group;
	}

	/** With the separators of the prices. */
	public static function of_shop(): self {
		return new self(
			html_entity_decode( wc_get_price_decimal_separator(), ENT_QUOTES, 'UTF-8' ),
			html_entity_decode( wc_get_price_thousand_separator(), ENT_QUOTES, 'UTF-8' )
		);
	}

	/**
	 * A decimal with a point. Text that is no number in this format stays as it is, for the evaluation to refuse.
	 */
	public function read( string $text ): string {
		$bare = (string) preg_replace( array( '/^[\t\r\n\p{Z}]+|[\t\r\n\p{Z}]+$/Du', '/^\x{2212}/u' ), array( '', '-' ), $text );

		if ( '' === $bare ) {
			// Nothing but space, or no valid text at all.
			return 1 === preg_match( '//u', $text ) ? '' : $text;
		}

		// The space between thousands has several forms, and nobody sees which one it is.
		$group   = 1 === preg_match( '/^\p{Z}$/Du', $this->group ) ? '\p{Z}' : preg_quote( $this->group, '/' );
		$grouped = '' === $group ? '' : "|[1-9][0-9]{0,2}(?:{$group}[0-9]{3})+";
		$decimal = preg_quote( $this->decimal, '/' );

		if ( 1 !== preg_match( "/^(-?)([0-9]+{$grouped})(?:{$decimal}([0-9]+))?\$/Du", $bare, $parts ) ) {
			return $text;
		}

		return $parts[1] . preg_replace( '/[^0-9]/', '', $parts[2] ) . ( isset( $parts[3] ) ? ".{$parts[3]}" : '' );
	}

	/**
	 * For a field or a sentence. Without a separator between thousands, so that read() always understands it.
	 *
	 * @param int $decimals How many places it has at least, such as those of a currency.
	 */
	public function write( string $number, int $decimals = 0 ): string {
		if ( 1 !== preg_match( '/^(-?[0-9]+)(?:\.([0-9]+))?$/D', $number, $parts ) ) {
			return $number;
		}

		$fraction = str_pad( $parts[2] ?? '', $decimals, '0' );

		return $parts[1] . ( '' === $fraction ? '' : $this->decimal . $fraction );
	}
}
