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
}
