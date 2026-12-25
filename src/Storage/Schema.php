<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Closure;

/**
 * The tables, as the steps that create and change them.
 *
 * A step that has been released never changes; a change of the tables is a new step with the next number. Every
 * step can run again after it was interrupted halfway, and none may take long: a backfill belongs in Action
 * Scheduler. Keys are ascii_bin, dates are UTC.
 */
final class Schema {
	/** Every table, by its name without prefixes. */
	public const TABLES = array( 'definitions', 'revisions', 'refs', 'requests', 'locks', 'scopes' );

	/** Those with what people have written, and its index. The others hold what a request needs for a moment. */
	public const CONTENT = array( 'definitions', 'revisions', 'refs', 'scopes' );

	/**
	 * @return array<int, Closure(Database): void> By version.
	 */
	public static function steps(): array {
		return array(
			1 => self::create_locks( ... ),
			2 => self::create_definitions( ... ),
			3 => self::create_revisions( ... ),
			4 => self::create_references( ... ),
			5 => self::create_requests( ... ),
			6 => self::create_scopes( ... ),
			7 => self::add_updated_by( ... ),
		);
	}

	/** Also runs before the first step, because the migration itself needs a lease. */
	public static function create_locks( Database $database ): void {
		$database->run(
			'CREATE TABLE IF NOT EXISTS %i (
				name varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				owner char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				expires_at datetime NOT NULL,
				PRIMARY KEY (name),
				KEY expires_at (expires_at)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4',
			Database::table( 'locks' )
		);
	}

	/** A new table of definitions beside old revisions: none of its definitions may get the history of another one. */
	public static function skip_used_ids( Database $database ): void {
		$definitions = Database::table( 'definitions' );
		$last        = (int) $database->value( 'SELECT MAX(definition_id) FROM %i', Database::table( 'revisions' ) );

		if ( $last > (int) $database->value( 'SELECT COALESCE( MAX(id), 0 ) FROM %i', $definitions ) ) {
			$database->run( 'ALTER TABLE %i AUTO_INCREMENT = %d', $definitions, $last + 1 );
		}
	}

	private static function create_definitions( Database $database ): void {
		$database->run(
			'CREATE TABLE IF NOT EXISTS %i (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				definition_key varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				title varchar(200) NOT NULL,
				preset varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				status varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				priority bigint NOT NULL,
				published_revision bigint unsigned DEFAULT NULL,
				draft longtext NOT NULL,
				lock_version bigint unsigned NOT NULL,
				owner bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY definition_key (definition_key),
				KEY status (status, priority, definition_key)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4',
			Database::table( 'definitions' )
		);
	}

	private static function create_revisions( Database $database ): void {
		$database->run(
			'CREATE TABLE IF NOT EXISTS %i (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				definition_id bigint unsigned NOT NULL,
				revision bigint unsigned NOT NULL,
				document longtext NOT NULL,
				schema_version int unsigned NOT NULL,
				content_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				author bigint unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY definition_revision (definition_id, revision)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4',
			Database::table( 'revisions' )
		);
	}

	private static function create_references( Database $database ): void {
		$database->run(
			'CREATE TABLE IF NOT EXISTS %i (
				definition_id bigint unsigned NOT NULL,
				revision bigint unsigned NOT NULL,
				kind varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				object_id bigint unsigned NOT NULL,
				occurrence varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				PRIMARY KEY (definition_id, revision, kind, object_id, occurrence),
				KEY object (kind, object_id)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4',
			Database::table( 'refs' )
		);
	}

	private static function create_requests( Database $database ): void {
		$database->run(
			'CREATE TABLE IF NOT EXISTS %i (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				session_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				request_id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				input_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				state varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				group_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				expires_at datetime NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY session_request (session_hash, request_id),
				KEY expires_at (expires_at)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4',
			Database::table( 'requests' )
		);
	}

	/** The scope of the published revision of each definition, beside its documents: a part of the index. */
	private static function create_scopes( Database $database ): void {
		$database->run(
			'CREATE TABLE IF NOT EXISTS %i (
				definition_id bigint unsigned NOT NULL,
				revision bigint unsigned NOT NULL,
				content_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				product_id bigint NOT NULL,
				scope longtext NOT NULL,
				checksum char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				PRIMARY KEY (definition_id)
			) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4',
			Database::table( 'scopes' )
		);
	}

	/** Who made the last change of a definition. It stays 0, nobody known, for one that was not changed since this step. */
	private static function add_updated_by( Database $database ): void {
		$table = Database::table( 'definitions' );

		if ( null === $database->value( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'updated_by' ) ) {
			$database->run( 'ALTER TABLE %i ADD COLUMN updated_by bigint unsigned NOT NULL DEFAULT 0 AFTER updated_at', $table );
		}
	}
}
