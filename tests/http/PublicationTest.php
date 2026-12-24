<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Storage\StoredRevision;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ManyHosts;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A publication that takes several requests, by processes that compete or die. Undisturbed it takes five: three parts, a
 * comparison and the end.
 */
final class PublicationTest extends HttpTestCase {
	private const HOSTS = 250;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		ManyHosts::add( self::HOSTS, 0 );
	}

	protected function setUp(): void {
		foreach ( array( 'scopes', 'refs', 'revisions', 'definitions' ) as $table ) {
			DefinitionStore::database()->run( 'DELETE FROM %i', Database::table( $table ) );
		}

		DefinitionStore::database()->run( "DELETE FROM %i WHERE option_name LIKE 'cwchoice\_check\_%%'", Database::store_table( 'options' ) );
		wp_cache_flush();
	}

	/**
	 * @return array<string, array{string, bool, bool}> The statement at which the process dies, whether that is still
	 *         carried out, and whether the new revision is in force afterwards.
	 */
	public static function ends(): array {
		return array(
			'before the first part is stored'            => array( 'cwchoice_check_', false, false ),
			'after the first part is stored'             => array( 'cwchoice_check_', true, false ),
			'while others wait for the end'              => array( 'START TRANSACTION', true, false ),
			'before the revision is written'             => array( 'cwchoice_revisions', false, false ),
			'after the revision is written'              => array( 'cwchoice_revisions', true, false ),
			'before the definition points to it'         => array( 'UPDATE `wp_cwchoice_definitions`', false, false ),
			'after the definition points to it'          => array( 'UPDATE `wp_cwchoice_definitions`', true, false ),
			'before the end of the transaction'          => array( 'COMMIT', false, false ),
			'after the transaction, before the clean-up' => array( 'DELETE FROM `wp_options`', false, true ),
		);
	}

	#[DataProvider( 'ends' )]
	public function test_a_dead_process_leaves_the_old_revision_or_the_new_one( string $text, bool $after, bool $is_new ): void {
		$stored = self::published( 'note' );
		$next   = array( 'note', $stored->lock_version, 1 );

		$this->assertNull( Worker::run( 'publish_in_steps_and_die', array( 'publish', $next, $text, $after ) ), 'It has not died.' );
		$this->assertSame( $is_new ? 2 : 1, self::find( 'note' )->published_revision );
		$this->assertSame( $is_new ? array( 2, 1 ) : array( 1 ), self::history( $stored->id ) );

		$seen = Worker::run( 'publish_in_steps', array( 'publish', $next ) );
		$this->assertSame( $is_new ? 'stale_revision' : 'published 2', end( $seen ) );
		$this->assertSame( array( 2, 1 ), self::history( $stored->id ) );
	}

	/** A closed tab, and another process that goes on with what it has left. */
	public function test_the_check_survives_its_process(): void {
		self::draft( 'note' );

		$this->assertSame( array( 100, 200 ), Worker::run( 'publish_in_steps', array( 'publish', array( 'note', 1, null ), 2 ) ) );
		$this->assertSame( 'draft', self::find( 'note' )->status->value );
		$this->assertSame( array( 250, 250, 'published 1' ), Worker::run( 'publish_in_steps', array( 'publish', array( 'note', 1, null ) ) ) );
	}

	/** Two tabs, or two people: one wins, and the others read that somebody else was faster. */
	public function test_of_parallel_publications_one_wins(): void {
		$stored = self::draft( 'note' );

		for ( $round = 0; $round < 4; $round++ ) {
			$task   = array( 'publish', array( 'note', $round + 1, 0 === $round ? null : $round ) );
			$ends   = array_map( static fn( array $seen ): string => (string) end( $seen ), Worker::together( array_map( static fn(): Worker => new Worker( 'publish_in_steps', $task ), range( 1, 3 ) ) ) );
			$number = $round + 1;
			sort( $ends );

			$this->assertSame( array( "published $number", 'stale_revision', 'stale_revision' ), $ends );
			$this->assertSame( range( $number, 1 ), self::history( $stored->id ) );
		}
	}

	/** They ask for the same answers under the same ID, so no host could be sold with both. */
	public function test_two_definitions_that_do_not_fit_are_never_both_in_force(): void {
		for ( $round = 0; $round < 5; $round++ ) {
			$this->setUp();
			$names = array( 'note', 'other' );
			array_map( self::draft( ... ), $names );
			$ends = array_map( static fn( array $seen ): string => (string) end( $seen ), Worker::together( array_map( static fn( string $name ): Worker => new Worker( 'publish_in_steps', array( 'publish', array( $name, 1, null ) ) ), $names ) ) );
			sort( $ends );

			$this->assertSame( array( 'id_collision', 'published 1' ), $ends );
			$states = array_map( static fn( string $name ): string => self::find( $name )->status->value, $names );
			sort( $states );
			$this->assertSame( array( 'draft', 'published' ), $states );
		}
	}

	private static function draft( string $key ): StoredDefinition {
		$document = array(
			'id'       => $key,
			'revision' => null,
			'nodes'    => array( json_decode( '{"id":"note","kind":"field","type":"text","label":"Note"}' ) ),
			'rules'    => array(),
			'targets'  => (object) array(
				'include' => array( (object) array( 'category' => ManyHosts::category() ) ),
				'exclude' => array(),
			),
		);

		return DefinitionStore::open()->create( 'Note', DefinitionStore::fixture( 'cable@7', $document ) );
	}

	private static function published( string $key ): StoredDefinition {
		return DefinitionStore::open()->publish( $key, self::draft( $key )->lock_version, null );
	}

	private static function find( string $key ): StoredDefinition {
		wp_cache_flush();

		return DefinitionStore::open()->find( $key ) ?? self::fail( 'There is none.' );
	}

	/** @return list<int> */
	private static function history( int $id ): array {
		return array_map( static fn( StoredRevision $revision ): int => $revision->revision, ( new Revisions( DefinitionStore::database() ) )->history( $id ) );
	}
}
