<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

enum ProductType: string {
	case Simple    = 'simple';
	case Variable  = 'variable';
	case Variation = 'variation';

	/** Bundles, subscriptions and everything else that brings its own cart logic. */
	case Other = 'other';
}
