<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

/**
 * The operators of a rule condition.
 */
enum Operator: string {
	case All      = 'all';
	case Any      = 'any';
	case Not      = 'not';
	case Eq       = 'eq';
	case Ne       = 'ne';
	case In       = 'in';
	case Contains = 'contains';
	case Lt       = 'lt';
	case Lte      = 'lte';
	case Gt       = 'gt';
	case Gte      = 'gte';
	case IsSet    = 'isSet';
	case IsUnset  = 'isUnset';
	case Between  = 'between';

	/** Need a number on both sides. */
	public const ORDERING = array( self::Lt, self::Lte, self::Gt, self::Gte );

	/** Compare an operand with a literal. */
	public const COMPARISONS = array( self::Eq, self::Ne, self::In, self::Contains, ...self::ORDERING );
}
