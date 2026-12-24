<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

final readonly class Operand {
	/**
	 * @param string $name Node ID, attribute axis, or the property of the host or customer.
	 */
	public function __construct(
		public OperandSource $source,
		public string $name,
	) {}

	/**
	 * The node whose state the operand reads, if any.
	 */
	public function node_id(): ?string {
		return in_array( $this->source, array( OperandSource::Field, OperandSource::Slot, OperandSource::Count ), true ) ? $this->name : null;
	}
}
