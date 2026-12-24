<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Something to look at. It has no answer; a rule can only hide it.
 */
final readonly class DisplayNode extends Node {
	public const TYPES = array( 'heading', 'paragraph', 'image', 'html', 'separator', 'section' );

	/**
	 * @param int|null $image_id Of an image, whose label is the text that stands in for it. Null for every other type.
	 */
	public function __construct(
		string $id,
		string $type,
		string $label,
		string $help,
		bool $visible,
		public string $content,
		public ?int $image_id,
	) {
		parent::__construct( $id, 'display', $type, $label, $help, false, $visible );
	}

	public function rule_word(): string {
		return 'field';
	}

	public function takes_input(): bool {
		return false;
	}

	public function refuse_comparison( Operator $operator, string|int|bool|array|null $literal ): IssueCode {
		return IssueCode::InvalidReference;
	}
}
