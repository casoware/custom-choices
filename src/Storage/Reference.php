<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

/** One place in a published definition that names a product, a term or an attribute. */
final readonly class Reference {
	/**
	 * @param string $definition_key
	 * @param string $occurrence     Path in the document, such as `targets/include/0` or `nodes/2/source/products/0`.
	 */
	public function __construct(
		public string $definition_key,
		public int $revision,
		public string $occurrence,
	) {}
}
