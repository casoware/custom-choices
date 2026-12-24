<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use RuntimeException;

/**
 * Nobody can say which choices a product has, or who charges for them. It may not be sold, neither as it is nor with
 * choices, until the merchant has decided or repaired its definitions.
 */
final class UnclearHost extends RuntimeException {
	/**
	 * @param non-empty-list<Issue> $issues What clients get to know.
	 * @param string                $reason For the log: which definition it is and what to do.
	 */
	public function __construct( public readonly array $issues, string $reason ) {
		parent::__construct( $reason );
	}

	/** Another plugin charges for options of the product as well. */
	public static function owned( int $product_id ): self {
		return new self( array( new Issue( IssueCode::OwnerConflict, 'host' ) ), "Another plugin charges for options of product $product_id, too." );
	}

	public function is_owned(): bool {
		return IssueCode::OwnerConflict === $this->issues[0]->error;
	}
}
