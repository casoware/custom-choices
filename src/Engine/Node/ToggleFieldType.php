<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\Node;

final class ToggleFieldType extends BoundFieldType {
	public function types(): array {
		return array( 'toggle' );
	}

	/**
	 * Off is an answer; it buys nothing and does not satisfy a required control.
	 */
	public function normalize( Node $node, string|bool|array $given ): string|bool|array {
		return $given;
	}
}
