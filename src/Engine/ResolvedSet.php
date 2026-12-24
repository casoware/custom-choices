<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\Scope;

/** The definitions that are in force for one host. */
final readonly class ResolvedSet {
	/**
	 * @param array<string, int> $revisions Revision by definition, in the order in which they apply.
	 * @param list<Issue>        $issues    Why it cannot be said which definitions apply. The host may not be sold then.
	 */
	public function __construct(
		public array $revisions,
		public array $issues,
	) {}

	/** The revision set: `id@revision`, joined with +. */
	public function key(): string {
		return implode( '+', array_map( static fn( string $id, int $revision ): string => "$id@$revision", array_keys( $this->revisions ), $this->revisions ) );
	}
}
