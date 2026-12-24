<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

enum ReferenceKind: string {
	case Product   = 'product';
	case Variation = 'variation';
	case Category  = 'category';
	case Tag       = 'tag';

	/** A global attribute, by the ID of its taxonomy in WooCommerce. */
	case Attribute = 'attribute';
}
