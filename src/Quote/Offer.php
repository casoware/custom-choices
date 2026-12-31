<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan;

/**
 * The answer to a selection: the plan for this customer and cart, or why there is none.
 */
final readonly class Offer {
	/**
	 * @param Plan|null   $plan   Null when the selection could not be read or the product cannot be sold.
	 * @param list<Issue> $issues Of the plan, or why there is none.
	 */
	private function __construct(
		public ?Plan $plan,
		public array $issues,
	) {}

	public static function of( Plan $plan ): self {
		return new self( $plan, $plan->issues );
	}

	public static function unreadable( InvalidInput $error ): self {
		return new self( null, $error->issues );
	}

	/** The product cannot be sold at all, whatever was selected. */
	public static function refused( UnclearHost $refusal ): self {
		return new self( null, $refusal->issues );
	}

	/**
	 * Nobody can open the page of the product.
	 *
	 * @param list<Issue> $issues Why it cannot be sold.
	 */
	public static function closed( array $issues ): self {
		return new self( null, array() === $issues ? array( new Issue( IssueCode::ProductUnavailable, 'host' ) ) : $issues );
	}

	/** @phpstan-assert-if-true !null $this->plan */
	public function is_valid(): bool {
		return null !== $this->plan && array() === $this->issues;
	}

	/** Whether this is the offer that the shopper saw. */
	public function matches( string $quote_fingerprint ): bool {
		return hash_equals( (string) $this->plan?->quote_fingerprint, $quote_fingerprint );
	}

	/**
	 * What changed since a plan of the same group was accepted: `none`, `cheaper`, `dearer` or `blocked`.
	 *
	 * @param array{fingerprint: string|null, basis: string, amounts: array<string, int>} $record From Plan::record().
	 */
	public function change_since( array $record ): string {
		return $this->plan?->change_since( $record )->value ?? 'blocked';
	}

	/**
	 * The same without what the form has put right since: questions that went without a loss, and those that came with their
	 * default.
	 *
	 * @param list<string> $gone     Their paths.
	 * @param list<string> $answered Paths of questions and lists that have an answer by now.
	 */
	public function without_settled( array $gone, array $answered ): self {
		return new self( $this->plan, array_values( array_filter( $this->issues, static fn( Issue $issue ): bool => ! in_array( $issue->path, IssueCode::Required === $issue->error ? $answered : $gone, true ) ) ) );
	}

	/**
	 * What is wrong, in the language of the shopper.
	 *
	 * @return list<string>
	 */
	public function messages(): array {
		return IssueText::all( $this->issues, $this->plan );
	}
}
