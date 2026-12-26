<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;

/** Something that keeps a host from being imported, or that the reviewer has to know. */
final readonly class Problem {
	/** The import wrote a definition that is not valid. Nothing that the user did explains it. */
	public const FAULT = 'plugin_fault';

	/** Parts of a definition that the import writes, and the empty ones. */
	private const PARTS = array( 'schemaVersion', 'id', 'revision', 'title', 'preset', 'priority', 'placement', 'targets', 'package', 'nodes', 'rules', 'replaces', 'example', 'translations' );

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

	/**
	 * What speaks against the definition that the import wrote, at the dropdown and option that it was written from. Its
	 * place in the document is for the log.
	 *
	 * @param list<array{SourceGroup, int|null}> $origins See DocumentBuilder::origins().
	 */
	public static function of_issue( Issue $issue, int $host_id, array $origins ): self {
		$at     = 1 === preg_match( '~^nodes/([0-9]+)(?:/options/([0-9]+))?~', $issue->path, $found ) ? $origins[ (int) $found[1] ][0] ?? null : null;
		$index  = $origins[ (int) ( $found[1] ?? -1 ) ][1] ?? ( isset( $found[2] ) ? (int) $found[2] : null );
		$option = null === $index ? null : $at?->options[ $index ] ?? null;
		$reason = match ( true ) {
			// Issues between several definitions begin with the ID of one of them, or name the product.
			'' !== $issue->path && ! in_array( explode( '/', $issue->path )[0], self::PARTS, true )                              => 'other_definition',
			IssueCode::Unreachable === $issue->error && null !== $at && array() === array_filter( $at->options, static fn( SourceOption $one ): bool => $one->is_visible ) => 'no_visible_options',
			IssueCode::LimitExceeded === $issue->error && 'nodes' === $issue->path                                               => 'too_many_dropdowns',
			IssueCode::LimitExceeded === $issue->error && str_ends_with( $issue->path, '/amount' )                              => 'amount_too_large',
			default                                                                                                              => self::FAULT,
		};

		return new self( $issue->error, $at->key ?? (string) $host_id, $reason, $issue->path, options: null === $option ? array() : array( $option->index ) );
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
