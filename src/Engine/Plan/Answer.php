<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

/**
 * One question and what the shopper said, as an order has to remember it.
 *
 * Not answered, no, "none" and "supplied with the product" stay different.
 */
final readonly class Answer {
	public const OMITTED = 'omitted';

	/** An answer that is a value and not an option. */
	public const VALUE = 'value';

	/**
	 * @param string                        $path         Occurrence path of the question.
	 * @param string                        $outcome      OMITTED, VALUE, or the outcome of the option.
	 * @param string|bool|list<string>|null $value        Normalized; option IDs of a choice.
	 * @param list<string>                  $labels       What the shopper read: the labels of the chosen options.
	 * @param bool                          $is_private   Only for the customer's form and for staff.
	 * @param list<string>                  $codes        Internal codes of the chosen options. Staff only.
	 * @param list<string>                  $instructions For production. Staff only.
	 */
	public function __construct(
		public string $path,
		public string $node,
		public string $label,
		public string $type,
		public string $outcome,
		public string|bool|array|null $value = null,
		public array $labels = array(),
		public bool $is_private = false,
		public array $codes = array(),
		public array $instructions = array(),
	) {}

	/**
	 * @return array<string, mixed>|null Null when the answer is private.
	 */
	public function public_data(): ?array {
		return $this->is_private ? null : array(
			'path'    => $this->path,
			'label'   => $this->label,
			'type'    => $this->type,
			'outcome' => $this->outcome,
			'value'   => $this->value,
			'labels'  => $this->labels,
		);
	}

	/**
	 * Everything, for staff and the order.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'path'         => $this->path,
			'node'         => $this->node,
			'label'        => $this->label,
			'type'         => $this->type,
			'outcome'      => $this->outcome,
			'value'        => $this->value,
			'labels'       => $this->labels,
			'private'      => $this->is_private,
			'codes'        => $this->codes,
			'instructions' => $this->instructions,
		);
	}
}
