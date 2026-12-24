<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

/**
 * A control as the form shows it. Everything in it is public. A hidden control has no details.
 */
final readonly class ControlView {
	/**
	 * @param string               $path    Occurrence path; a question about a chosen product has one per product.
	 * @param bool                 $enabled False when a rule disabled it.
	 * @param string               $reason  Why it is disabled, in the words of the merchant.
	 * @param array<string, mixed> $details Of its kind: options, products, limits.
	 */
	public function __construct(
		public string $path,
		public string $node,
		public string $kind,
		public ?string $type,
		public string $label,
		public string $help,
		public bool $visible,
		public bool $enabled,
		public bool $required,
		public string $reason,
		public array $details,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$head = array(
			'path'    => $this->path,
			'node'    => $this->node,
			'kind'    => $this->kind,
			'type'    => $this->type,
			'visible' => $this->visible,
		);

		return $this->visible ? $head + array(
			'label'    => $this->label,
			'help'     => $this->help,
			'enabled'  => $this->enabled,
			'required' => $this->required,
			'reason'   => $this->reason,
		) + $this->details : $head;
	}
}
