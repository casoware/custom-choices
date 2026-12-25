<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/**
 * What was found for the hosts from one product to another.
 *
 * @phpstan-type PartData array{after: int, until: int|null, facts: string, issues: list<array{string, string}>, problems: list<array{string, string, int, bool, bool, string|null}>, current: bool}
 */
final readonly class CheckedPart {
	/**
	 * @param int                  $after      The part begins behind this product.
	 * @param int|null             $until      Its last product. Null when it has no end: products can still come.
	 * @param string               $facts      Of HostFacts, read before the check.
	 * @param list<Issue>          $issues     With other definitions.
	 * @param list<ProductProblem> $problems
	 * @param bool                 $is_current Whether nothing has changed since, as far as the running comparison is.
	 */
	public function __construct(
		public int $after,
		public ?int $until,
		public string $facts,
		public array $issues,
		public array $problems,
		public bool $is_current,
	) {}

	public function marked( bool $is_current ): self {
		return new self( $this->after, $this->until, $this->facts, $this->issues, $this->problems, $is_current );
	}

	/**
	 * @return PartData
	 */
	public function to_array(): array {
		return array(
			'after'    => $this->after,
			'until'    => $this->until,
			'facts'    => $this->facts,
			'issues'   => array_map( static fn( Issue $issue ): array => array( $issue->error->value, $issue->path ), $this->issues ),
			'problems' => array_map( static fn( ProductProblem $problem ): array => array( $problem->issue->error->value, $problem->issue->path, $problem->product_id, $problem->is_unclear, $problem->has_choices, $problem->needed_by ), $this->problems ),
			'current'  => $this->is_current,
		);
	}

	/**
	 * @param PartData $data
	 */
	public static function from_array( array $data ): self {
		return new self(
			$data['after'],
			$data['until'],
			$data['facts'],
			array_map( static fn( array $issue ): Issue => new Issue( IssueCode::from( $issue[0] ), $issue[1] ), $data['issues'] ),
			array_map( static fn( array $problem ): ProductProblem => new ProductProblem( new Issue( IssueCode::from( $problem[0] ), $problem[1] ), $problem[2], $problem[3], $problem[4], $problem[5] ), $data['problems'] ),
			$data['current']
		);
	}
}
