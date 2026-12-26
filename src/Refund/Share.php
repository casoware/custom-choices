<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

/** Units of one line with the money that belongs to them. Either can be zero. */
final readonly class Share {
	public function __construct(
		public int $units,
		public Amounts $amounts,
	) {}

	public function plus( self $other ): self {
		return new self( $this->units + $other->units, $this->amounts->plus( $other->amounts ) );
	}

	public function minus( self $other ): self {
		return new self( $this->units - $other->units, $this->amounts->minus( $other->amounts ) );
	}

	/** Whether another share can be taken from this one. */
	public function covers( self $other ): bool {
		$rest = $this->minus( $other );

		return $rest->units >= 0 && ! $rest->amounts->has_debt();
	}

	public function is_zero(): bool {
		return 0 === $this->units && $this->amounts->is_zero();
	}

	/**
	 * @return array{units: int, net: int, taxes: object}
	 */
	public function to_array(): array {
		return array( 'units' => $this->units ) + $this->amounts->to_array();
	}

	/**
	 * @return self|null Null when the data are no share.
	 */
	public static function from( mixed $data ): ?self {
		$units   = is_array( $data ) ? $data['units'] ?? null : null;
		$amounts = Amounts::from( $data );

		return is_int( $units ) && null !== $amounts ? new self( $units, $amounts ) : null;
	}
}
