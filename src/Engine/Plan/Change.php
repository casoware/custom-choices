<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Plan;

/**
 * What happened to a group between two evaluations.
 */
enum Change: string {
	/** Same lines, amounts and answers. A newer revision can be adopted silently. */
	case None = 'none';

	/** Otherwise the same and not dearer: apply the amounts and say so. */
	case Cheaper = 'cheaper';

	/** Otherwise the same, but the shopper has to accept the amounts. */
	case Dearer = 'dearer';

	/** It cannot be bought any more, or it would be another build. */
	case Blocked = 'blocked';
}
