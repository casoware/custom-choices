<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

/**
 * Goods that travel together. Every physical unit is in one package; services are in none.
 */
final readonly class Package {
	/** The host with everything that is installed in it. */
	public const ASSEMBLY = 'assembly';

	/** Loose products beside it. */
	public const SEPARATE = 'separate';

	/**
	 * @param array<string, int> $contents   Units by path of the line.
	 * @param int                $containers Equal finished units that the package consists of.
	 * @param int                $grams      Of the whole package.
	 * @param int                $value      Minor units of its lines, and of a host that is not shipped but sold for them.
	 * @param array{int, int, int}|null $size Length, width and height of a container in millimeters. Null for those of the host.
	 * @param int|null           $shipping_class Term ID. Null for that of the host.
	 * @param bool               $is_container Whether the definition says that there is one container for each host unit.
	 */
	public function __construct(
		public string $id,
		public array $contents,
		public int $containers,
		public int $grams,
		public int $value,
		public ?array $size = null,
		public ?int $shipping_class = null,
		public bool $is_container = false,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'id'         => $this->id,
			'contents'   => (object) $this->contents,
			'containers' => $this->containers,
			'grams'      => $this->grams,
			'value'      => $this->value,
		) + ( null === $this->size ? array() : array_combine( array( 'lengthMm', 'widthMm', 'heightMm' ), $this->size ) ) + ( null === $this->shipping_class ? array() : array( 'shippingClass' => $this->shipping_class ) ) + ( $this->is_container ? array( 'container' => true ) : array() );
	}
}
