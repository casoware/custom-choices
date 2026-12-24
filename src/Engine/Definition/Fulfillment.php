<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * How a component reaches the customer.
 */
enum Fulfillment: string {
	case Installed = 'installed';
	case Loose     = 'loose';
	case Virtual   = 'virtual';
}
