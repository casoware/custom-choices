<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * How the unit price of a component is found.
 */
enum PriceMode: string {
	case Catalog        = 'catalog';
	case Included       = 'included';
	case Fixed          = 'fixed';
	case AmountOff      = 'amountOff';
	case PercentOff     = 'percentOff';
	case PercentPayable = 'percentPayable';
	case PercentOfHost  = 'percentOfHost';
	case Answer         = 'answer';
}
