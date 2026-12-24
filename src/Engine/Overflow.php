<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use RangeException;

/**
 * A number outside the range in which the engine counts exactly. The evaluator turns it into an issue.
 */
final class Overflow extends RangeException {
	public function __construct() {
		parent::__construct( 'The number is too large to be exact.' );
	}
}
