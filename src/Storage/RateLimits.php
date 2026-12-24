<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;

/**
 * Counts what one caller does within a minute.
 *
 * The counters are rows in the table that WooCommerce has for this purpose and cleans up every day.
 */
final readonly class RateLimits {
	private const WINDOW = MINUTE_IN_SECONDS;

	public function __construct( private Database $database ) {}

	/**
	 * Count one more action.
	 *
	 * @param string $action Such as `quote`.
	 * @param string $caller Who does it. Only a hash is stored.
	 * @param int    $limit  Actions per minute.
	 * @return bool False when the caller has used up the minute. Without the table nothing is limited.
	 */
	public function take( string $action, string $caller, int $limit ): bool {
		$now = Clock::now()->getTimestamp();

		try {
			// One statement, so that parallel requests count one after the other. It changes nothing when nothing is left.
			return 0 < $this->database->run(
				'INSERT INTO %i (rate_limit_key, rate_limit_expiry, rate_limit_remaining) VALUES (%s, %d, %d)
				ON DUPLICATE KEY UPDATE
					rate_limit_remaining = IF(rate_limit_expiry <= %d, VALUES(rate_limit_remaining), IF(rate_limit_remaining > 0, rate_limit_remaining - 1, 0)),
					rate_limit_expiry = IF(rate_limit_expiry <= %d, VALUES(rate_limit_expiry), rate_limit_expiry)',
				Database::store_table( 'wc_rate_limits' ),
				"cwchoice_{$action}_" . hash_hmac( 'sha256', $caller, wp_salt( 'nonce' ) ),
				$now + self::WINDOW,
				$limit - 1,
				$now,
				$now
			);
		} catch ( StorageFailure $error ) {
			wc_get_logger()->error( 'Requests could not be counted: ' . $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			return true;
		}
	}
}
