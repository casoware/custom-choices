<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use RuntimeException;

/**
 * Nobody can say which choices a product has. It may not be sold, neither as it is nor with choices, until the
 * merchant has repaired its definitions.
 */
final class UnclearHost extends RuntimeException {
	/**
	 * @param non-empty-list<Issue> $issues What clients get to know.
	 * @param string                $reason For the log: which definition it is and what to do.
	 */
	public function __construct( public readonly array $issues, string $reason ) {
		parent::__construct( $reason );
	}
}
