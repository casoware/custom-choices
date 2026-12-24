<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Collects issues in the order in which they are found.
 */
final class Issues {
	/** Structural issues are reported malformed parts first, then unknown properties, then limits. */
	private const STRUCTURE_ORDER = array( IssueCode::MalformedInput, IssueCode::UnexpectedProperty, IssueCode::DuplicatePath, IssueCode::LimitExceeded );

	/** @var list<Issue> */
	private array $issues = array();

	public function add( IssueCode $code, string $path ): void {
		$this->issues[] = new Issue( $code, $path );
	}

	public function is_empty(): bool {
		return array() === $this->issues;
	}

	public function count(): int {
		return count( $this->issues );
	}

	/**
	 * @return list<Issue>
	 */
	public function all(): array {
		return $this->issues;
	}

	/**
	 * @return list<Issue>
	 */
	public function in_structure_order(): array {
		$rank   = static fn( Issue $issue ): int => (int) array_search( $issue->error, self::STRUCTURE_ORDER, true );
		$issues = $this->issues;
		usort( $issues, static fn( Issue $a, Issue $b ): int => $rank( $a ) <=> $rank( $b ) );

		return $issues;
	}
}
