<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

/**
 * A control as the form shows it. What to_array() returns is public; the reasons for what a rule hides are only for the
 * server, so that a form can say why an answer is gone. A hidden control has no details.
 */
final readonly class ControlView {
	/**
	 * @param string                $path           Occurrence path; a question about a chosen product has one per product.
	 * @param bool                  $enabled        False when a rule disabled it.
	 * @param string                $reason         Why a rule disabled or hid it, in the words of the merchant.
	 * @param array<string, mixed>  $details        Of its kind: options, products, limits.
	 * @param array<string, string> $hidden_options Why a rule hid an option, by option ID.
	 * @param bool                  $is_as_preset   Whether the answer is the default of the merchant and costs nothing.
	 *                                              When the question goes, the shopper loses nothing with it.
	 * @param list<array{product: int, amount: int}>|null $reference What the option costs that amounts are shown relative
	 *                                              to, by product and for the whole quantity. Null without one.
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
		public array $hidden_options = array(),
		public bool $is_as_preset = false,
		public ?array $reference = null,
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
