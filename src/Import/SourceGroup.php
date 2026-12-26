<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/** One dropdown of a host, as the source has it. */
final readonly class SourceGroup {
	/** Names the group within a store. The same field ID on two hosts means two groups. */
	public string $key;

	/**
	 * @param string             $field_id      With all its digits; larger than a browser can count.
	 * @param string             $display       `select`, `radiobutton` or `images`.
	 * @param string             $raw_default   As stored; empty for none.
	 * @param int|null           $default_index The option that is preselected. Null when there is none, or not a possible one.
	 * @param list<SourceOption> $options       Hidden ones included.
	 * @param list<string>       $unknown       Names of properties that are not imported.
	 * @param array<string, string> $dropped    Those of them that a shopper would notice, with their value.
	 */
	public function __construct(
		public int $host_id,
		public string $field_id,
		public string $name,
		public string $display,
		public bool $is_required,
		public string $description,
		public bool $shows_description,
		public string $placeholder,
		public string $raw_default,
		public ?int $default_index,
		public array $options,
		public array $unknown,
		public array $dropped = array(),
	) {
		$this->key = "$host_id/local/$field_id";
	}

	/**
	 * @return list<int>
	 */
	public function hidden_indexes(): array {
		return array_values( array_map( static fn( SourceOption $option ): int => $option->index, array_filter( $this->options, static fn( SourceOption $option ): bool => ! $option->is_visible ) ) );
	}

	/**
	 * What a shopper can answer: the index of a visible option, or null for no answer.
	 *
	 * @return list<int|null>
	 */
	public function answers(): array {
		$visible = array_values( array_diff( array_keys( $this->options ), $this->hidden_indexes() ) );

		return $this->is_required ? $visible : array( null, ...$visible );
	}
}
