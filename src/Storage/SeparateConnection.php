<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use wpdb;

/**
 * A second connection to the database of the site. Its statements take effect at once, whatever transaction
 * the rest of the request has open.
 */
final class SeparateConnection extends wpdb {
	public function __construct() {
		parent::__construct( constant( 'DB_USER' ), constant( 'DB_PASSWORD' ), constant( 'DB_NAME' ), constant( 'DB_HOST' ) );
	}

	/**
	 * WordPress ends the request with an error page when it cannot connect. Here the caller decides.
	 *
	 * @param bool $allow_bail Ignored.
	 */
	public function db_connect( $allow_bail = true ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- The signature is given.
		if ( ! parent::db_connect( false ) ) {
			throw new StorageFailure( 'The database refused a second connection.' );
		}

		return true;
	}
}
