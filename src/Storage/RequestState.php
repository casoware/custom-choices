<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

enum RequestState: string {
	/** To be carried out, or interrupted while it was. */
	case Pending = 'pending';

	/** Carried out; a replay gets the same group. */
	case Done = 'done';

	/** Undone completely; the same request may try again. */
	case Failed = 'failed';

	/** Carried out, and its group has been removed since. */
	case Removed = 'removed';
}
