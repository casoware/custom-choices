<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\Node;
use stdClass;

/**
 * How nodes of one kind, or of some types of a kind, are written in a definition.
 *
 * A new kind or field type implements this and is added with NodeKinds::with(); nothing else in the reader,
 * the validator or the publication checks knows the kinds. Node\NodeType adds how they are evaluated.
 */
interface NodeKind {
	/**
	 * Value of the property `kind`.
	 */
	public function kind(): string;

	/**
	 * Values of the property `type` that this class handles; empty for a kind without types.
	 *
	 * @return list<string>
	 */
	public function types(): array;

	/**
	 * Properties that these nodes use besides id, kind and type, in the order in which issues are reported.
	 * The schema accepts the properties of all kinds on every node; shape() is stricter.
	 *
	 * @return array<string, Shape>
	 */
	public function properties( DefinitionShapes $shapes ): array;

	/**
	 * What a node of this kind has to look like to be read.
	 */
	public function shape( DefinitionShapes $shapes ): Shape;

	/**
	 * @param stdClass $data A node that has the shape.
	 */
	public function read( stdClass $data, DefinitionReader $reader ): Node;

	/**
	 * Publication checks that need nothing but the node.
	 */
	public function check( Node $node, string $path, Issues $issues ): void;
}
