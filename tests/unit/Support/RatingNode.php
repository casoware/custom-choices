<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Support;

use Casoware\CustomChoices\Engine\Definition\Binding;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\IssueCode;

final readonly class RatingNode extends Node {
	/**
	 * @param list<Binding> $bindings
	 */
	public function __construct( string $id, string $label, bool $required, public array $bindings ) {
		parent::__construct( $id, 'rating', null, $label, '', $required, true );
	}

	public function rule_word(): string {
		return 'field';
	}

	public function refuse_comparison( Operator $operator, string|int|bool|array|null $literal ): ?IssueCode {
		return is_string( $literal ) ? null : IssueCode::MalformedInput;
	}
}
