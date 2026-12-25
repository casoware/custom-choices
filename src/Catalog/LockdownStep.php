<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

/** What one part of a lockdown or of a restoration did. */
final readonly class LockdownStep {
	/**
	 * @param int       $changed Products and variations with another status now.
	 * @param int       $left    What is still to do.
	 * @param list<int> $kept    Those that somebody has given another status since. They keep it.
	 */
	public function __construct(
		public int $changed,
		public int $left,
		public array $kept = array(),
	) {}

	/** Without any, another part would come to the same. */
	public function has_progress(): bool {
		return $this->changed > 0 || array() !== $this->kept;
	}

	public function and( self $next ): self {
		return new self( $this->changed + $next->changed, $next->left, array( ...$this->kept, ...$next->kept ) );
	}
}
