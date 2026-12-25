<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront\Fields;

use Casoware\CustomChoices\Quote\PriceText;

/**
 * What an answer may be, in words. The browser enforces none of it: it counts characters differently and says it in a
 * language of its own.
 */
final readonly class Limits {
	public function __construct(
		private NumberFormat $numbers,
		private PriceText $prices,
		private int $decimals,
	) {}

	/**
	 * @param array<string, mixed> $control Of the form.
	 * @return string Empty when anything goes.
	 */
	public function of( array $control ): string {
		$limits = match ( true ) {
			'amount' === $control['type']                  => array( $this->range( $control, $this->money( ... ) ), $this->step( $control, $this->money( ... ) ) ),
			'number' === $control['type']                  => array( $this->range( $control, $this->numbers->write( ... ) ), $this->step( $control, $this->numbers->write( ... ) ) ),
			isset( $control['select'] )                    => array( $control['multiple'] ? self::selected( $control['select']['min'], $control['select']['max'] ) : '' ),
			isset( $control['fill'] )                      => array( self::filled( $control['fill']['min'], $control['fill']['max'] ) ),
			array_key_exists( 'maxSelected', $control )    => array( self::selected( $control['minSelected'], $control['maxSelected'] ) ),
			'url' === $control['type']                     => array( __( 'starting with https:// or http://', 'casoware-custom-choices' ), self::characters( $control['minGraphemes'] ?? null, $control['maxGraphemes'] ?? null ) ),
			default                                        => array( self::characters( $control['minGraphemes'] ?? null, $control['maxGraphemes'] ?? null ), self::charset( $control['charset'] ?? 'any' ) ),
		};

		return implode( ' · ', array_filter( $limits ) );
	}

	/**
	 * The keyboard of a phone for a number. The ones for numbers have no minus on some phones.
	 *
	 * @param array<string, mixed> $control
	 */
	public static function keyboard( array $control ): string {
		$is_signed = 'amount' !== $control['type'] && ! self::counts_units( $control ) && str_starts_with( $control['min'] ?? '-', '-' );

		return $is_signed ? 'text' : ( self::is_whole( $control ) ? 'numeric' : 'decimal' );
	}

	/**
	 * @param array<string, mixed> $control
	 */
	private static function is_whole( array $control ): bool {
		$step = $control['step'] ?? null;

		return 0 === ( $control['scale'] ?? null ) || self::counts_units( $control ) || ( null !== $step && ! str_contains( $step . ( $control['min'] ?? '' ), '.' ) );
	}

	/**
	 * Whether the number is the number of units of a product.
	 *
	 * @param array<string, mixed> $control
	 */
	private static function counts_units( array $control ): bool {
		return in_array( 'answer', array_column( $control['products'] ?? array(), 'per' ), true );
	}

	/**
	 * @param array<string, mixed>     $control
	 * @param callable(string): string $write
	 */
	private function range( array $control, callable $write ): string {
		$min = $control['min'] ?? null;
		$max = $control['max'] ?? null;

		return match ( true ) {
			null !== $min && null !== $max => sprintf(
				/* translators: 1: smallest and 2: largest number or amount. */
				__( '%1$s to %2$s', 'casoware-custom-choices' ),
				$write( $min ),
				$write( $max )
			),
			/* translators: %s: smallest number or amount. */
			null !== $min                  => sprintf( __( 'At least %s', 'casoware-custom-choices' ), $write( $min ) ),
			/* translators: %s: largest number or amount. */
			null !== $max                  => sprintf( __( 'Up to %s', 'casoware-custom-choices' ), $write( $max ) ),
			default                        => '',
		};
	}

	/**
	 * @param array<string, mixed>     $control
	 * @param callable(string): string $write
	 */
	private function step( array $control, callable $write ): string {
		$step  = $control['step'] ?? null;
		$scale = $control['scale'] ?? null;

		return match ( true ) {
			null !== $step && ( '1' !== $step || ! self::is_whole( $control ) ) => sprintf(
				/* translators: %s: number or amount, such as 0.5: from the smallest value on, every 0.5. */
				__( 'in steps of %s', 'casoware-custom-choices' ),
				$write( $step )
			),
			self::is_whole( $control )      => 'amount' === $control['type'] ? __( 'whole amounts', 'casoware-custom-choices' ) : __( 'whole numbers', 'casoware-custom-choices' ),
			null !== $scale && $scale > 0   => sprintf(
				/* translators: %s: number of digits. */
				_n( 'up to %s decimal place', 'up to %s decimal places', $scale, 'casoware-custom-choices' ),
				number_format_i18n( $scale )
			),
			default                         => '',
		};
	}

	/** An amount as the shop writes its prices. One that is finer than the currency stays a number. */
	private function money( string $amount ): string {
		list( $whole, $fraction ) = array( ...explode( '.', $amount, 2 ), '' );

		return strlen( $fraction ) > $this->decimals ? $this->numbers->write( $amount ) : $this->prices->write( (int) ( $whole . str_pad( $fraction, $this->decimals, '0' ) ) );
	}

	private static function characters( ?int $min, ?int $max ): string {
		return match ( true ) {
			null !== $min && null !== $max => sprintf(
				/* translators: 1: smallest and 2: largest number of characters. */
				__( '%1$s to %2$s characters', 'casoware-custom-choices' ),
				number_format_i18n( $min ),
				number_format_i18n( $max )
			),
			null !== $max                  => sprintf(
				/* translators: %s: largest number of characters. */
				_n( 'Up to %s character', 'Up to %s characters', $max, 'casoware-custom-choices' ),
				number_format_i18n( $max )
			),
			null !== $min                  => sprintf(
				/* translators: %s: smallest number of characters. */
				_n( 'At least %s character', 'At least %s characters', $min, 'casoware-custom-choices' ),
				number_format_i18n( $min )
			),
			default                        => '',
		};
	}

	private static function charset( string $charset ): string {
		return match ( $charset ) {
			'letters'      => __( 'letters only', 'casoware-custom-choices' ),
			'digits'       => __( 'digits only', 'casoware-custom-choices' ),
			'alphanumeric' => __( 'letters and digits only', 'casoware-custom-choices' ),
			default        => '',
		};
	}

	/** How many units of all products together. */
	private static function filled( int $min, int $max ): string {
		return match ( true ) {
			$min === $max => sprintf(
				/* translators: %s: number of items that fill a box. */
				_n( '%s item in total', '%s items in total', $max, 'casoware-custom-choices' ),
				number_format_i18n( $max )
			),
			$min > 0      => sprintf(
				/* translators: 1: smallest and 2: largest number of items in a box. */
				__( '%1$s to %2$s items in total', 'casoware-custom-choices' ),
				number_format_i18n( $min ),
				number_format_i18n( $max )
			),
			default       => sprintf(
				/* translators: %s: largest number of items in a box. */
				_n( 'Up to %s item in total', 'Up to %s items in total', $max, 'casoware-custom-choices' ),
				number_format_i18n( $max )
			),
		};
	}

	private static function selected( ?int $min, ?int $max ): string {
		$min = 0 === $min ? null : $min;

		return match ( true ) {
			null !== $min && $min === $max => sprintf(
				/* translators: %s: number of options. */
				__( 'Choose %s', 'casoware-custom-choices' ),
				number_format_i18n( $min )
			),
			null !== $min && null !== $max => sprintf(
				/* translators: 1: smallest and 2: largest number of options. */
				__( 'Choose %1$s to %2$s', 'casoware-custom-choices' ),
				number_format_i18n( $min ),
				number_format_i18n( $max )
			),
			null !== $max                  => sprintf(
				/* translators: %s: largest number of options. */
				__( 'Choose up to %s', 'casoware-custom-choices' ),
				number_format_i18n( $max )
			),
			null !== $min                  => sprintf(
				/* translators: %s: smallest number of options. */
				__( 'Choose at least %s', 'casoware-custom-choices' ),
				number_format_i18n( $min )
			),
			default                        => '',
		};
	}
}
