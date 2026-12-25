<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** Something that the author of a definition should know, such as what a tax class does. It keeps nothing from being published. */
final readonly class Warning {
	/**
	 * @param string                 $code  See Rest\DefinitionsWarnings.
	 * @param non-empty-list<string> $names Products or coupons.
	 * @param list<string>           $parts Products behind the choices that are the reason, where the names are main products.
	 */
	public function __construct( public string $code, public array $names, public array $parts = array() ) {}
}
