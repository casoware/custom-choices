<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

enum DefinitionStatus: string {
	/** Never published. */
	case Draft = 'draft';

	case Published = 'published';

	/** Has a published revision that is not in force for now. */
	case Paused = 'paused';

	case Trashed = 'trashed';
}
