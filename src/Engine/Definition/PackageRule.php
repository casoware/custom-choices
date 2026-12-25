<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * How the goods of a build travel. Everything but the mode describes the container of an assembled build.
 */
final readonly class PackageRule {
	/** Like the main product, which is also what happens without a rule. */
	public const HOST = 'host';

	/** One container for each main product, with the installed parts in it. */
	public const ASSEMBLED = 'assembled';

	/** Only the parts. The main product stands for them and is not shipped. */
	public const LOOSE = 'loose';

	/** Nothing. */
	public const VIRTUAL = 'virtual';

	/**
	 * @param string|null                $weight         `fixed`, `tare_plus_parts`, or that of the main product.
	 * @param array{int, int, int}|null  $size           Length, width and height in millimeters. Null for those of the main product.
	 * @param int|null                   $shipping_class Term ID. Null for that of the main product.
	 */
	public function __construct(
		public string $mode,
		public ?string $weight,
		public ?int $tare_grams,
		public ?int $fixed_grams,
		public ?array $size = null,
		public ?int $shipping_class = null,
	) {}
}
