<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Publication checks that slots and boxes share.
 */
final class ProductNodeCheck {
	public static function price( ProductNode $node, string $path, Issues $issues ): void {
		if ( PriceMode::Answer === $node->price->mode ) {
			$issues->add( IssueCode::InvalidReference, "$path/price/mode" );
		}
	}
}
