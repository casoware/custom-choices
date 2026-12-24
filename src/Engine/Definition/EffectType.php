<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * What a rule does to a node.
 */
enum EffectType: string {
	case Hide      = 'hide';
	case Disable   = 'disable';
	case Require   = 'require';
	case AllowOnly = 'allowOnly';
	case Exclude   = 'exclude';
	case Units     = 'units';
}
