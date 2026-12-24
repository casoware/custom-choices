<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

enum StockStatus: string {
	case InStock     = 'instock';
	case OutOfStock  = 'outofstock';
	case OnBackorder = 'onbackorder';
}
