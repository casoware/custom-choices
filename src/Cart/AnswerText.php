<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

/**
 * An answer in words, the same in the cart and in the order. Whoever prints it escapes it, with literal() before.
 */
final class AnswerText {
	/** See Plan\Answer. */
	private const OMITTED = 'omitted';

	/**
	 * @param array<string, mixed> $answer   Of a plan or of a snapshot.
	 * @param string               $currency In which an amount was entered.
	 * @param int|null             $decimals Of that currency; null for those of the shop.
	 * @return string Empty for a question that was not answered.
	 */
	public static function of( array $answer, string $currency, ?int $decimals ): string {
		$value = $answer['value'];

		return match ( true ) {
			self::OMITTED === $answer['outcome'] => '',
			array() !== $answer['labels']        => implode( ', ', $answer['labels'] ),
			true === $value                      => __( 'Yes', 'casoware-custom-choices' ),
			false === $value                     => __( 'No', 'casoware-custom-choices' ),
			'amount' === $answer['type']         => self::money( (string) $value, $currency, $decimals ),
			'number' === $answer['type']         => str_replace( '.', wc_get_price_decimal_separator(), (string) $value ),
			default                              => implode( ', ', (array) $value ),
		};
	}

	/**
	 * Before esc_html(), which takes an entity in the text for one of its own: `&amp;` on an engraving is five
	 * characters, not one.
	 */
	public static function literal( string $text ): string {
		return str_replace( '&', '&amp;', $text );
	}

	/** The way the shop writes prices. */
	private static function money( string $amount, string $currency, ?int $decimals ): string {
		$format = array( 'currency' => $currency ) + ( null === $decimals ? array() : array( 'decimals' => $decimals ) );

		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, $format ) ), ENT_QUOTES, 'UTF-8' );
	}
}
