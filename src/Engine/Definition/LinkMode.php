<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * Whether a chosen product belongs to the group, is an ordinary retail row, or the shopper decides.
 */
enum LinkMode: string {
	case Linked      = 'linked';
	case Independent = 'independent';
	case Shopper     = 'shopper';
}
