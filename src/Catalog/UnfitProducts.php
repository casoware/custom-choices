<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use RuntimeException;

/** Products in the store do not fit a definition, so it is not put in force. */
final class UnfitProducts extends RuntimeException {
	/**
	 * @param non-empty-list<ProductProblem> $problems
	 * @param list<Issue>                    $issues   What else speaks against it: the document or other definitions.
	 */
	public function __construct( public readonly array $problems, public readonly array $issues = array() ) {
		parent::__construct( "{$problems[0]->issue->error->value} at \"{$problems[0]->issue->path}\", product {$problems[0]->product_id}" );
	}
}
