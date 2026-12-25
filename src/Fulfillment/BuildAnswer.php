<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/** One question and its answer, for whoever makes the product. */
final readonly class BuildAnswer {
	/**
	 * @param string       $about        Name of the chosen product that the question is about. Empty for the main product.
	 * @param string       $text         In the words that the customer read. Empty when it was not answered.
	 * @param list<string> $codes        Internal codes of the chosen options.
	 * @param list<string> $instructions For production.
	 * @param bool         $is_private   Not to be shown to anybody else.
	 * @param bool         $is_erased    Whether there was an answer that was removed with the personal data.
	 * @param string       $path         Of the question, unique in the build.
	 */
	public function __construct(
		public string $about,
		public string $label,
		public string $text,
		public bool $is_answered,
		public array $codes,
		public array $instructions,
		public bool $is_private,
		public bool $is_erased = false,
		public string $path = '',
	) {}
}
