<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Selection\Choice;
use Casoware\CustomChoices\Engine\Validation\SelectionReader;

/**
 * What a shopper submits, unchanged. A key that is missing from a map was not answered; false, "", "0" and
 * the ID of an option without an outcome are answers.
 */
final readonly class Selection {
	/**
	 * @param array<string, string>                   $attributes         Of the host, by axis.
	 * @param string                                  $revisions          `id@revision`, joined with + for several definitions.
	 * @param array<string, string|bool|list<string>> $answers            By node ID.
	 * @param array<string, array<string, string>>    $binding_attributes By occurrence path, then by axis.
	 * @param list<Choice>                            $choices
	 * @param string                                  $canonical          The selection as it was submitted, in canonical JSON.
	 */
	public function __construct(
		public int $host_id,
		public ?int $variation_id,
		public array $attributes,
		public int $quantity,
		public string $revisions,
		public array $answers,
		public array $binding_attributes,
		public array $choices,
		private string $canonical,
	) {}

	/**
	 * @throws InvalidInput When the text is too long, not JSON or not a selection.
	 */
	public static function from_json( string $json ): self {
		return self::from_data( Json::decode( $json, SelectionReader::MAX_BYTES, SelectionReader::MAX_DEPTH ) );
	}

	/**
	 * @param mixed $data Decoded JSON with objects as stdClass.
	 * @throws InvalidInput When it is not a selection.
	 */
	public static function from_data( mixed $data ): self {
		return ( new SelectionReader() )->read( $data );
	}

	/**
	 * @return list<string> `id@revision` in the resolved order.
	 */
	public function revision_keys(): array {
		return explode( '+', $this->revisions );
	}

	/**
	 * The host product or its variation.
	 */
	public function concrete_host_id(): int {
		return $this->variation_id ?? $this->host_id;
	}

	public function canonical_json(): string {
		return $this->canonical;
	}

	/**
	 * Issues of the first evaluation phase that need no definition: repeated paths, then the number of lines.
	 *
	 * @return list<Issue>
	 */
	public function structure_issues(): array {
		$issues = array();
		$seen   = array();

		foreach ( $this->choices as $index => $choice ) {
			if ( isset( $seen[ $choice->path ] ) ) {
				$issues[] = new Issue( IssueCode::DuplicatePath, "choices/$index/path" );
			}

			$seen[ $choice->path ] = true;
		}

		// The host is a line as well.
		if ( count( $this->choices ) >= SelectionReader::MAX_LINES ) {
			$issues[] = new Issue( IssueCode::LimitExceeded, 'choices' );
		}

		return $issues;
	}
}
