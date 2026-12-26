<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Policy\Denial;
use Casoware\CustomChoices\Storage\Refused;
use RuntimeException;
use Throwable;

/**
 * An operation that is not carried out, with the issues that say why.
 */
final class Rejection extends RuntimeException {
	/**
	 * @param non-empty-list<Issue> $issues
	 * @param Offer|null            $offer  What could be bought instead, or the offer that has the issues.
	 */
	private function __construct(
		public readonly array $issues,
		public readonly ?Offer $offer = null,
		?Throwable $previous = null,
	) {
		parent::__construct( $issues[0]->error->value, 0, $previous );
	}

	/**
	 * @param string $code Of IssueCode, such as `cart_conflict`.
	 */
	public static function because( string $code, string $path = '', ?Offer $offer = null ): self {
		return new self( array( new Issue( IssueCode::from( $code ), $path ) ), $offer );
	}

	/**
	 * @param non-empty-list<Issue> $issues
	 */
	public static function with( array $issues, ?Offer $offer = null ): self {
		return new self( $issues, $offer );
	}

	/** The code of the first issue. */
	public function code(): string {
		return $this->issues[0]->error->value;
	}

	/** The HTTP status of the first issue. */
	public function http_status(): int {
		return $this->issues[0]->http_status();
	}

	/**
	 * In the language of the shopper.
	 *
	 * @return list<string>
	 */
	public function messages(): array {
		return IssueText::all( $this->issues, $this->offer?->plan );
	}

	/**
	 * What a client gets to know, message included.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function details(): array {
		return array_map(
			fn( Issue $issue ): array => $issue->to_array() + array(
				'message' => IssueText::all( array( $issue ), $this->offer?->plan )[0],
				'place'   => StockIssue::place( $issue, $this->offer?->plan ),
			),
			$this->issues
		);
	}

	/** For the Store API, which turns it into the answer of the request. */
	public function denial(): Denial {
		return Denial::because( $this->code(), implode( ' ', $this->messages() ), $this->http_status(), $this->details() );
	}

	/**
	 * What a failure of any module means for the shopper. Whatever has no meaning of its own is `commit_failed`.
	 */
	public static function from( Throwable $error ): self {
		return match ( true ) {
			$error instanceof self         => $error,
			$error instanceof InvalidInput => new self( $error->issues, null, $error ),
			$error instanceof Refused      => new self( array( new Issue( $error->error ) ), null, $error ),
			default                        => new self( array( new Issue( IssueCode::CommitFailed ) ), null, $error ),
		};
	}
}
