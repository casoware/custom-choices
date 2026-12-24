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
	 * @param int                $value      Minor units of its lines.
	 */
	public function __construct(
		public string $id,
		public array $contents,
		public int $containers,
		public int $grams,
		public int $value,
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
		);
	}
}
