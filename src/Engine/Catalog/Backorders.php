<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Catalog;

enum Backorders: string {
	case No     = 'no';
	case Notify = 'notify';
	case Yes    = 'yes';
}
