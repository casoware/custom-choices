<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

/**
 * Where a product may be sold.
 */
enum SalesMode: string {
	case Retail        = 'retail';
	case Both          = 'both';
	case ComponentOnly = 'component_only';
	case Disabled      = 'disabled';

	/** Modes in which it is sold on its own. */
	public const STANDALONE = array( self::Retail, self::Both );

	/** Modes in which it can be part of a group. */
	public const COMPONENT = array( self::ComponentOnly, self::Both );

	/**
	 * Whether a product may be bought on its own. A parent limits what its variations permit.
	 *
	 * @param SalesMode|null $own    Null without a policy.
	 * @param SalesMode|null $parent The same for the parent; null without one.
	 */
	public static function sells_standalone( ?SalesMode $own, ?SalesMode $parent ): bool {
		return in_array( $own ?? self::Retail, self::STANDALONE, true ) && in_array( $parent ?? self::Retail, self::STANDALONE, true );
	}

	/**
	 * Whether a product may be part of a group. Without a policy it has not been approved for that; a variation
	 * without one follows its parent.
	 */
	public static function sells_as_component( ?SalesMode $own, ?SalesMode $parent, bool $is_variation ): bool {
		$limits = $is_variation ? array( $own ?? $parent ?? self::Retail, $parent ?? self::Retail ) : array( $own ?? self::Retail );

		return array() === array_filter( $limits, static fn( SalesMode $mode ): bool => ! in_array( $mode, self::COMPONENT, true ) );
	}

	/** The mode with these channels. */
	public static function of( bool $is_standalone, bool $is_component ): self {
		return match ( true ) {
			$is_standalone => $is_component ? self::Both : self::Retail,
			$is_component  => self::ComponentOnly,
			default        => self::Disabled,
		};
	}
}
