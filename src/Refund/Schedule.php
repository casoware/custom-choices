<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Order\Snapshot;

/**
 * What a customer paid for each unit of a group, after coupons and with the taxes of WooCommerce. It is made once,
 * when the order is made, and never changes: what has been returned since is read from the refunds of the order.
 *
 * | Key                  | Content                                                                          |
 * |----------------------|----------------------------------------------------------------------------------|
 * | currency, decimals   | Of the order                                                                     |
 * | lines                | Path, parent and units; `perHost` and `optional`, see ScheduledLine              |
 * | lines.net            | `each`: minor units that every unit has; `more`: so many units have one more     |
 * | lines.taxes          | The same for each rate                                                           |
 *
 * A saving on the main product is part of its amount already, so each line has one amount to divide.
 */
final readonly class Schedule {
	/** Path of the main product. */
	public const HOST = 'host';

	/**
	 * @param array<string, ScheduledLine> $lines By path, the host first.
	 */
	public function __construct(
		public string $group,
		public string $currency,
		public int $decimals,
		public array $lines,
	) {}

	/**
	 * @return self|null Null when the order was recorded before the snapshot had amounts that add up.
	 */
	public static function of( Snapshot $snapshot ): ?self {
		$lines = array();

		foreach ( $snapshot->lines() as $path => $line ) {
			if ( true === $line['independent'] ) {
				continue;
			}

			$paid = Amounts::from( $line['item']['paid'] ?? null );

			if ( null === $paid || $paid->has_debt() || ! is_bool( $line['perHost'] ?? null ) || $line['units'] < 1 ) {
				return null;
			}

			$lines[ $path ] = new ScheduledLine( $path, $line['parent'], $line['units'], $line['perHost'], $line['removable'] || true === ( $line['optional'] ?? null ), $paid );
		}

		return array() === $lines || ! is_int( $snapshot->data['decimals'] ?? null ) ? null : new self( $snapshot->group_id(), $snapshot->data['currency'], $snapshot->data['decimals'], $lines );
	}

	/**
	 * Whether every unit of the main product comes back with its share of a line. What the customer could leave out does
	 * not, and neither does anything that belongs to it.
	 */
	public function goes_with_host( string $path ): bool {
		$line    = $this->lines[ $path ];
		$is_part = self::HOST !== $path && $line->per_host;
		$others  = $this->lines;

		while ( null !== $line && ! $line->optional ) {
			// Each once, whatever somebody wrote into the order.
			unset( $others[ $line->path ] );
			$line = $others[ $line->parent ] ?? null;
		}

		return $is_part && null === $line;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'currency' => $this->currency,
			'decimals' => $this->decimals,
			'lines'    => array_values(
				array_map(
					static function ( ScheduledLine $line ): array {
						$split = static fn( int $amount ): array => array(
							'each' => intdiv( $amount, $line->units ),
							'more' => $amount % $line->units,
						);

						return array(
							'path'     => $line->path,
							'parent'   => $line->parent,
							'units'    => $line->units,
							'perHost'  => $line->per_host,
							'optional' => $line->optional,
							'net'      => $split( $line->paid->net ),
							'taxes'    => (object) array_map( $split, $line->paid->taxes ),
						);
					},
					$this->lines
				)
			),
		);
	}

	/**
	 * @param mixed $data Decoded JSON of to_array().
	 * @return self|null Null when it cannot be read.
	 */
	public static function from( string $group, mixed $data ): ?self {
		if ( ! is_array( $data ) || ! is_string( $data['currency'] ?? null ) || ! is_int( $data['decimals'] ?? null ) || ! is_array( $data['lines'] ?? null ) ) {
			return null;
		}

		$lines = array();

		foreach ( $data['lines'] as $line ) {
			$is_line = is_array( $line ) && is_string( $line['path'] ?? null ) && is_string( $line['parent'] ?? null ) && is_int( $line['units'] ?? null ) && $line['units'] > 0
				&& is_bool( $line['perHost'] ?? null ) && is_bool( $line['optional'] ?? null ) && is_array( $line['taxes'] ?? null );

			if ( ! $is_line ) {
				return null;
			}

			$whole = static fn( mixed $part ): ?int => is_int( $part['each'] ?? null ) && is_int( $part['more'] ?? null ) ? $part['each'] * $line['units'] + $part['more'] : null;
			$paid  = Amounts::from(
				array(
					'net'   => $whole( $line['net'] ?? null ),
					'taxes' => array_map( $whole, $line['taxes'] ),
				)
			);

			if ( null === $paid || $paid->has_debt() ) {
				return null;
			}

			$lines[ $line['path'] ] = new ScheduledLine( $line['path'], $line['parent'], $line['units'], $line['perHost'], $line['optional'], $paid );
		}

		return array() === $lines ? null : new self( $group, $data['currency'], $data['decimals'], $lines );
	}
}
