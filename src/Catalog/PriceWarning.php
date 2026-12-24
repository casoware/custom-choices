<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** Something about taxes or coupons that the author of a definition should know. It keeps nothing from being published. */
final readonly class PriceWarning {
	/**
	 * @param string                 $code  See Rest\DefinitionsWarnings.
	 * @param non-empty-list<string> $names Products or coupons.
	 */
	public function __construct( public string $code, public array $names ) {}
}
