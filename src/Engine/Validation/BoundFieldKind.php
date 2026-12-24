<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

/**
 * A field whose bindings apply when it has an answer.
 */
abstract class BoundFieldKind extends FieldKind {
	public function properties( DefinitionShapes $shapes ): array {
		return parent::properties( $shapes ) + array( 'bindings' => Shape::list_of( $shapes->binding() ) );
	}

	protected function narrowed( DefinitionShapes $shapes ): array {
		return parent::narrowed( $shapes ) + array( 'bindings' => Shape::list_of( $shapes->usable_binding() ) );
	}
}
