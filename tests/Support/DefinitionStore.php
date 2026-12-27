<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Storage\Usage;

/** The definitions of the running store, and the ones of the vectors to put into it. */
final class DefinitionStore {
	public static function database(): Database {
		return new Database( $GLOBALS['wpdb'] );
	}

	public static function open(): Definitions {
		$database = self::database();

		return new Definitions( $database, new Revisions( $database ), new References( $database ), new Usage( $database ) );
	}

	/**
	 * A document of tests/fixtures/definitions.json.
	 *
	 * @param string               $key     Such as `cable@7`.
	 * @param array<string, mixed> $changes Properties of the document to replace; null removes one.
	 */
	public static function fixture( string $key, array $changes = array() ): string {
		$document = (object) array_filter( $changes + get_object_vars( Vectors::read( 'definitions.json' )->definitions->$key ), static fn( mixed $value ): bool => null !== $value );

		return Json::canonical( $document );
	}

	/**
	 * Create and publish a definition of the vectors. It keeps its revision number.
	 *
	 * @param array<string, mixed> $changes See fixture().
	 */
	public static function publish( string $key, array $changes = array() ): StoredDefinition {
		$stored = self::open()->create( "Definition $key", self::fixture( $key, $changes ) );

		return self::open()->publish( $stored->key, $stored->lock_version, null );
	}

	/**
	 * Publish the next revision of the only definition in force.
	 *
	 * @param string               $key     Of the document that it starts from, such as `cable@7`.
	 * @param array<string, mixed> $changes See fixture().
	 */
	public static function publish_next( string $key, array $changes ): StoredDefinition {
		$stored   = self::open()->with_status( DefinitionStatus::Published )[0];
		$revision = (int) $stored->published_revision;
		$draft    = self::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, self::fixture( $key, array( 'revision' => $revision + 1 ) + $changes ) );

		return self::open()->publish( $stored->key, $draft->lock_version, $revision );
	}
}
