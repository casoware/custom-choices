<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/** Something that keeps a host from being imported, or that the reviewer has to know. */
final readonly class Problem {
	/**
	 * @param string    $path        `800/local/123` for a group of a host, `800` for the host, empty for the source.
	 * @param string    $reason      Short name for texts, see Admin\ImportText.
	 * @param string    $property    Where in the source, such as `options[1].price`. Never the value itself.
	 * @param int|null  $row         Of a file, the line of names being 1.
	 * @param list<int> $options     Zero-based indexes of the options concerned.
	 * @param bool      $is_blocking Whether the host cannot be imported like this.
	 * @param int|null  $number      Open carts, or the ID of a product, as the reason says.
	 */
	public function __construct(
		public IssueCode $error,
		public string $path = '',
		public string $reason = '',
		public string $property = '',
		public ?int $row = null,
		public array $options = array(),
		public bool $is_blocking = true,
		public ?int $number = null,
	) {}

	public static function of_unreadable( Unreadable $error, string $path ): self {
		return new self( $error->error, $path, $error->reason, $error->property, $error->row );
	}

	public static function of_issue( Issue $issue, string $path ): self {
		return new self( $issue->error, $path, 'document', $issue->path );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'error'    => $this->error->value,
			'path'     => $this->path,
			'reason'   => $this->reason,
			'property' => $this->property,
			'row'      => $this->row,
			'options'  => $this->options,
			'blocking' => $this->is_blocking,
			'number'   => $this->number,
		);
	}
}
