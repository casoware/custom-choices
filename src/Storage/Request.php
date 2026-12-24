<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

/**
 * One cart operation of one session, as Requests::begin() found it.
 *
 * Pending means: carry it out. Every other state means that a replay arrived.
 */
final readonly class Request {
	/**
	 * @param string $group_id       The group of the first attempt, also when a replay proposed another one.
	 * @param bool   $is_interrupted Pending since an earlier attempt that never reported back. It may have stored the
	 *                               cart just before it died: look for the group there before carrying it out again.
	 */
	public function __construct(
		public string $session_hash,
		public string $request_id,
		public string $group_id,
		public RequestState $state,
		public bool $is_interrupted,
	) {}
}
