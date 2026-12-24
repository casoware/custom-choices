<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/**
 * One thing that is wrong, and where. The message for people is added where translations exist.
 *
 * The path of a structural or publication issue points into the document (`choices/0/units`,
 * `nodes/2/options/0/id`); the empty path is the document itself. Every other path names a node or an occurrence.
 */
final readonly class Issue {
	/**
	 * @param int|null                   $owner     Product that owns the stock.
	 * @param string|null                $attribute Variation axis.
	 * @param int|null                   $remaining Units that are left or missing.
	 * @param list<int|string>|null      $allowed   Values that would be accepted.
	 */
	public function __construct(
		public IssueCode $error,
		public string $path = '',
		public ?int $owner = null,
		public ?string $attribute = null,
		public ?int $remaining = null,
		public ?array $allowed = null,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'error' => $this->error->value,
			'path'  => $this->path,
		) + array_filter(
			array(
				'owner'     => $this->owner,
				'attribute' => $this->attribute,
				'remaining' => $this->remaining,
				'allowed'   => $this->allowed,
			),
			static fn( mixed $value ): bool => null !== $value
		) + array( 'httpStatus' => $this->http_status() );
	}

	public function http_status(): int {
		return match ( $this->error ) {
			IssueCode::MalformedInput, IssueCode::UnexpectedProperty, IssueCode::UnknownNode, IssueCode::UnknownOption,
			IssueCode::DuplicatePath, IssueCode::LimitExceeded => 400,
			IssueCode::ComponentOnly, IssueCode::ComponentOnlyDetach, IssueCode::NotAComponent, IssueCode::NotForSale => 403,
			IssueCode::ProductUnavailable, IssueCode::MissingPrice, IssueCode::MissingSku, IssueCode::OutOfStock, IssueCode::InsufficientStock,
			IssueCode::StaleRevision, IssueCode::QuoteChanged, IssueCode::CartConflict, IssueCode::RequestConflict, IssueCode::GroupGone,
			IssueCode::LinkedItem, IssueCode::LeaseBusy, IssueCode::UnmappedComponent, IssueCode::UnsupportedField,
			IssueCode::UnsupportedPriceType, IssueCode::SourceChanged, IssueCode::OwnerConflict, IssueCode::DuplicateKey,
			IssueCode::MalformedSource => 409,
			IssueCode::RateLimited => 429,
			IssueCode::CommitFailed => 500,
			default => 422,
		};
	}
}
