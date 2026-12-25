<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use RuntimeException;

/**
 * Nobody can say which choices a product has, or who charges for them, or its choices are taken off while it would lack
 * a part without them. It may not be sold, neither as it is nor with choices, until the merchant has decided, repaired
 * its definitions or published them again.
 */
final class UnclearHost extends RuntimeException {
	/**
	 * @param non-empty-list<Issue> $issues What clients get to know.
	 * @param string                $reason For the log: which definition it is and what to do.
	 * @param list<string>          $held_by See on_hold().
	 */
	public function __construct( public readonly array $issues, string $reason, public readonly array $held_by = array() ) {
		parent::__construct( $reason );
	}

	/** Another plugin charges for options of the product as well. */
	public static function owned( int $product_id ): self {
		return new self( array( new Issue( IssueCode::OwnerConflict, 'host' ) ), "Another plugin charges for options of product $product_id, too." );
	}

	/**
	 * Its definition is paused or in the trash, and without the choices the product would be sold without its parts.
	 *
	 * @param non-empty-list<string> $keys Of the definitions.
	 */
	public static function on_hold( int $product_id, array $keys ): self {
		return new self( array( new Issue( IssueCode::ProductUnavailable, 'host' ) ), "Product $product_id is not sold without its parts, and its definition " . implode( ', ', $keys ) . ' is paused or in the trash.', $keys );
	}

	/** Somebody has decided this, so it is nothing for the log. */
	public function is_on_hold(): bool {
		return array() !== $this->held_by;
	}

	public function is_owned(): bool {
		return IssueCode::OwnerConflict === $this->issues[0]->error;
	}
}
