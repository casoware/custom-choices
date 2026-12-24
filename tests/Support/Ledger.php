<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

/**
 * What a cart costs, worked out from the rules of WooCommerce with decimal arithmetic (BCMath). It uses neither the
 * plugin nor WooCommerce, so that both can be compared with it. Amounts are minor units; before they are rounded they
 * are decimal texts.
 *
 * @phpstan-type Rate array{id: int, percent: string, compound: bool}
 * @phpstan-type Row array{key: string, units: int, amount: int, shopRates: list<Rate>, rates: list<Rate>, isOnSale: bool, products: list<int>}
 * @phpstan-type Coupon array{type: string, amount: string, products: list<int>, excludesSale: bool, limit: int}
 * @phpstan-type Charged array{subtotal: numeric-string, total: numeric-string, taxes: array<int, numeric-string>}
 */
final readonly class Ledger {
	private const SCALE = 24;

	/** WooCommerce keeps this many decimals of a tax that it calculates in minor units. */
	private const TAX_DECIMALS = 6;

	/**
	 * @param bool $includes_tax  Whether prices are entered with tax.
	 * @param bool $one_price_for_all Whether a price with tax is the same wherever the customer lives.
	 * @param bool $rounds_late   Whether only the total is rounded, and not every row and tax.
	 * @param bool $is_exempt     Whether the customer pays no tax.
	 * @param bool $is_sequential Whether a coupon counts from what the one before has left.
	 * @param int  $stored_decimals Of an amount in an item of an order, beyond minor units.
	 */
	public function __construct(
		private bool $includes_tax,
		private bool $one_price_for_all,
		private bool $rounds_late,
		private bool $is_exempt,
		private bool $is_sequential,
		private int $stored_decimals,
	) {}

	/**
	 * @param list<Row>    $rows    In the order of the cart.
	 * @param list<Coupon> $coupons In the order in which WooCommerce applies them.
	 * @param bool         $is_calculated_again Whether the taxes are calculated again from the stored totals, as the Store API does.
	 * @return array{rows: array<string, Charged>, discounts: list<int>, total: int} Discounts by coupon, in the basis of the prices.
	 */
	public function bill( array $rows, array $coupons, bool $is_calculated_again ): array {
		$prices  = array_map( $this->price( ... ), $rows );
		$given   = $this->discounts( $rows, $prices, $coupons );
		$charged = array();
		$sum     = '0';

		foreach ( $rows as $index => $row ) {
			$left     = bcsub( $prices[ $index ], (string) array_sum( array_column( $given, $index ) ), self::SCALE );
			$subtotal = $this->without_tax( $prices[ $index ], $row['rates'] );
			$total    = $this->without_tax( $left, $row['rates'] );
			$taxes    = $this->is_exempt ? array() : ( $this->includes_tax ? self::contained( $left, $row['rates'] ) : self::added( $left, $row['rates'] ) );

			if ( $is_calculated_again && ! $this->is_exempt ) {
				$taxes = self::added( self::rounded( $total, $this->stored_decimals ), $row['rates'] );
			}

			$charged[ $row['key'] ] = compact( 'subtotal', 'total', 'taxes' );
			$sum                    = bcadd( $sum, $this->rounds_late ? $total : self::rounded( $total ), self::SCALE );

			foreach ( $taxes as $tax ) {
				$sum = bcadd( $sum, $this->rounds_late ? $tax : $this->rounded_tax( $tax ), self::SCALE );
			}
		}

		return array(
			'rows'      => $charged,
			'discounts' => array_map( static fn( array $by_row ): int => (int) self::rounded( self::text( array_sum( $by_row ) ) ), $given ),
			'total'     => (int) self::rounded( $sum ),
		);
	}

	/** @param numeric-string $tax */
	public function rounded_tax( string $tax ): string {
		// Half a unit of a tax that is contained in the price stays with the shop.
		return self::rounded( $tax, 0, $this->includes_tax );
	}

	/**
	 * Half up.
	 *
	 * @param numeric-string $amount Not negative.
	 * @return numeric-string
	 */
	public static function rounded( string $amount, int $decimals = 0, bool $is_half_down = false ): string {
		$half = bcdiv( '0.5', bcpow( '10', (string) $decimals ), self::SCALE );
		$up   = bcadd( $amount, $half, $decimals );

		return $is_half_down && 0 === bccomp( bcadd( $amount, $half, self::SCALE ), $up, self::SCALE ) ? bcsub( $up, bcpow( '0.1', (string) $decimals, $decimals ), $decimals ) : $up;
	}

	/**
	 * What the customer pays for a row before coupons, with tax when prices are entered with it.
	 *
	 * @param Row $row
	 * @return numeric-string
	 */
	private function price( array $row ): string {
		$amount = (string) $row['amount'];

		if ( ! $this->includes_tax ) {
			return $amount;
		}

		if ( $this->is_exempt ) {
			return self::rounded( self::less( $amount, self::contained( $amount, $this->one_price_for_all ? $row['rates'] : $row['shopRates'] ) ) );
		}

		if ( $this->one_price_for_all || $row['rates'] === $row['shopRates'] ) {
			return $amount;
		}

		$net = self::less( $amount, self::contained( $amount, $row['shopRates'] ) );

		return array_reduce( self::added( $net, $row['rates'] ), static fn( string $sum, string $tax ): string => bcadd( $sum, $tax, self::SCALE ), $net );
	}

	/**
	 * @param numeric-string $amount
	 * @param list<Rate>     $rates
	 * @return numeric-string
	 */
	private function without_tax( string $amount, array $rates ): string {
		return $this->includes_tax && ! $this->is_exempt ? self::less( $amount, self::contained( $amount, $rates ) ) : $amount;
	}

	/**
	 * @param numeric-string             $amount
	 * @param array<int, numeric-string> $taxes
	 * @return numeric-string
	 */
	private static function less( string $amount, array $taxes ): string {
		return array_reduce( $taxes, static fn( string $rest, string $tax ): string => bcsub( $rest, $tax, self::SCALE ), $amount );
	}

	/**
	 * Taxes on top of an amount. A compound rate also counts on the taxes before it.
	 *
	 * @param numeric-string $amount
	 * @param list<Rate>     $rates
	 * @return array<int, numeric-string> By rate.
	 */
	private static function added( string $amount, array $rates ): array {
		$taxes = array();

		foreach ( $rates as $rate ) {
			if ( ! $rate['compound'] ) {
				$taxes[ $rate['id'] ] = bcdiv( bcmul( $amount, $rate['percent'], self::SCALE ), '100', self::SCALE );
			}
		}

		foreach ( $rates as $rate ) {
			if ( $rate['compound'] ) {
				$basis                = array_reduce( $taxes, static fn( string $sum, string $tax ): string => bcadd( $sum, $tax, self::SCALE ), $amount );
				$taxes[ $rate['id'] ] = bcdiv( bcmul( $basis, $rate['percent'], self::SCALE ), '100', self::SCALE );
			}
		}

		return array_map( static fn( string $tax ): string => self::rounded( $tax, self::TAX_DECIMALS ), $taxes );
	}

	/**
	 * Taxes inside an amount.
	 *
	 * @param numeric-string $amount
	 * @param list<Rate>     $rates
	 * @return array<int, numeric-string> By rate.
	 */
	private static function contained( string $amount, array $rates ): array {
		$factor = '1';
		$simple = '0';

		foreach ( $rates as $rate ) {
			if ( ! $rate['compound'] ) {
				$simple = bcadd( $simple, bcdiv( $rate['percent'], '100', self::SCALE ), self::SCALE );
			}
		}

		$factor = bcadd( $factor, $simple, self::SCALE );

		foreach ( $rates as $rate ) {
			if ( $rate['compound'] ) {
				$factor = bcmul( $factor, bcadd( '1', bcdiv( $rate['percent'], '100', self::SCALE ), self::SCALE ), self::SCALE );
			}
		}

		return self::added( bcdiv( $amount, $factor, self::SCALE ), $rates );
	}

	/**
	 * What each coupon takes off each row.
	 *
	 * @param list<Row>            $rows
	 * @param list<numeric-string> $prices
	 * @param list<Coupon>         $coupons
	 * @return list<array<int, float>> By coupon and row.
	 */
	private function discounts( array $rows, array $prices, array $coupons ): array {
		// The dearest unit comes first.
		$order = array_keys( $rows );
		usort( $order, static fn( int $a, int $b ): int => bccomp( bcdiv( $prices[ $b ], (string) $rows[ $b ]['units'], self::SCALE ), bcdiv( $prices[ $a ], (string) $rows[ $a ]['units'], self::SCALE ), 9 ) );

		$given = array();
		$left  = static function ( int $row ) use ( &$given, $prices ): int {
			return (int) max( 0, round( (float) $prices[ $row ] - array_sum( array_column( $given, $row ) ) ) );
		};

		foreach ( $coupons as $number => $coupon ) {
			$given[ $number ] = array_fill_keys( array_keys( $rows ), 0.0 );
			$hit              = array_values( array_filter( $order, static fn( int $row ): bool => $left( $row ) > 0 && self::applies( $coupon, $rows[ $row ] ) ) );

			if ( 'fixed_cart' === $coupon['type'] ) {
				self::take_fixed( (float) $coupon['amount'], $hit, $rows, $left, $given[ $number ] );
				continue;
			}

			$used  = 0;
			$asked = 0.0;
			$taken = 0.0;

			foreach ( $hit as $row ) {
				$units   = $rows[ $row ]['units'];
				$count   = $coupon['limit'] > 0 ? min( $units, $coupon['limit'] - $used ) : $units;
				$used   += $count;
				$price   = $this->is_sequential ? (float) $left( $row ) : (float) $prices[ $row ];
				$allowed = $left( $row );

				if ( 'percent' === $coupon['type'] ) {
					$basis  = round( $price ) / $units * $count;
					$off    = min( $allowed, floor( $basis * ( (float) $coupon['amount'] / 100 ) ) );
					$asked += $basis;
				} else {
					$off = min( $allowed, $coupon['limit'] > 0 ? min( (float) $coupon['amount'], (float) $prices[ $row ] / $units ) * $count : (float) $coupon['amount'] * $count );
				}

				$given[ $number ][ $row ] += $off;
				$taken                    += $off;
			}

			// The percentage of everything counts, not the sum of the rounded parts.
			if ( 'percent' === $coupon['type'] ) {
				$rest = (int) round( $asked * ( (float) $coupon['amount'] / 100 ), 0, PHP_ROUND_HALF_DOWN ) - (int) $taken;
				self::take_units( $rest, $hit, $rows, $left, $given[ $number ] );
			}
		}

		return $given;
	}

	/**
	 * @param Coupon $coupon
	 * @param Row    $row
	 */
	private static function applies( array $coupon, array $row ): bool {
		return 'fixed_cart' === $coupon['type'] || ( ( array() === $coupon['products'] || array() !== array_intersect( $coupon['products'], $row['products'] ) ) && ! ( $coupon['excludesSale'] && $row['isOnSale'] ) );
	}

	/**
	 * An amount for the whole cart: the same for every unit, as often as it goes, and the rest one by one.
	 *
	 * @param list<int>            $hit
	 * @param list<Row>            $rows
	 * @param callable( int ): int $left
	 * @param array<int, float>    $given
	 */
	private static function take_fixed( float $amount, array $hit, array $rows, callable $left, array &$given ): void {
		$hit   = array_values( array_filter( $hit, static fn( int $row ): bool => $left( $row ) > 0 ) );
		$units = array_sum( array_map( static fn( int $row ): int => $rows[ $row ]['units'], $hit ) );

		if ( 0 === $units || $amount <= 0 ) {
			return;
		}

		$each = floor( $amount / $units );

		if ( $each < 1 ) {
			self::take_units( (int) $amount, $hit, $rows, $left, $given );
			return;
		}

		$taken = 0;

		foreach ( $hit as $row ) {
			$off            = min( $left( $row ), $each * $rows[ $row ]['units'] );
			$given[ $row ] += $off;
			$taken         += $off;
		}

		if ( $taken > 0 ) {
			self::take_fixed( $amount - $taken, $hit, $rows, $left, $given );
		}
	}

	/**
	 * One minor unit after the other.
	 *
	 * @param list<int>            $hit
	 * @param list<Row>            $rows
	 * @param callable( int ): int $left
	 * @param array<int, float>    $given
	 */
	private static function take_units( int $amount, array $hit, array $rows, callable $left, array &$given ): void {
		foreach ( $hit as $row ) {
			for ( $unit = 0; $unit < $rows[ $row ]['units'] && $amount > 0; $unit++ ) {
				$off            = min( 1, $left( $row ) );
				$given[ $row ] += $off;
				$amount        -= $off;
			}
		}
	}

	/** @return numeric-string */
	private static function text( float $amount ): string {
		return number_format( $amount, 10, '.', '' );
	}
}
