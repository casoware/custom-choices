<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

final class ToggleFieldKind extends BoundFieldKind {
	public function types(): array {
		return array( 'toggle' );
	}
}
