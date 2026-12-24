<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use RuntimeException;

/**
 * A PHP process of its own with its own database connection. It loads the store, waits, and then runs one method
 * of Tasks, so that several can start at the same moment.
 */
final class Worker {
	/** @var resource */
	private $process;

	/** @var array<int, resource> */
	private array $pipes = array();

	/**
	 * @param string      $task      Method of Tasks.
	 * @param list<mixed> $arguments Scalars and lists of them.
	 * @param string|null $site      Path of a site, such as `/two/`, when the store is a network; null for a single store.
	 */
	public function __construct( string $task, array $arguments = array(), ?string $site = null ) {
		$command = array( PHP_BINARY, __DIR__ . '/run-task.php', $task, (string) wp_json_encode( $arguments ) );
		$process = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Only separate processes compete like web requests.
			null === $site ? $command : array( ...$command, $site ),
			array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'pipe', 'w' ) ),
			$this->pipes
		);

		if ( false === $process ) {
			throw new RuntimeException( 'No process.' );
		}

		$this->process = $process;
	}

	/**
	 * Run workers at the same time.
	 *
	 * @param list<self> $workers
	 * @return list<mixed> What each task returned, or null when its process was killed.
	 */
	public static function together( array $workers ): array {
		array_walk( $workers, static fn( self $worker ) => $worker->start_when_ready( false ) );
		array_walk( $workers, static fn( self $worker ) => $worker->start_when_ready( true ) );

		return array_map( static fn( self $worker ): mixed => $worker->result(), $workers );
	}

	/**
	 * Run one task and wait for it.
	 *
	 * @param list<mixed> $arguments
	 */
	public static function run( string $task, array $arguments = array(), ?string $site = null ): mixed {
		return self::together( array( new self( $task, $arguments, $site ) ) )[0];
	}

	private function start_when_ready( bool $start ): void {
		if ( $start ) {
			fwrite( $this->pipes[0], "start\n" );
		} elseif ( "ready\n" !== fgets( $this->pipes[1] ) ) {
			throw new RuntimeException( 'A worker did not start: ' . stream_get_contents( $this->pipes[2] ) );
		}
	}

	private function result(): mixed {
		$output = (string) stream_get_contents( $this->pipes[1] );
		$errors = (string) stream_get_contents( $this->pipes[2] );

		// The signal is reported only once.
		while ( ( $status = proc_get_status( $this->process ) )['running'] ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			usleep( 1000 );
		}

		array_map( fclose( ... ), $this->pipes );
		proc_close( $this->process );

		if ( $status['signaled'] && 9 === $status['termsig'] ) {
			return null;
		}

		if ( 0 !== $status['exitcode'] || ! json_validate( $output ) ) {
			throw new RuntimeException( "A worker failed: $output $errors" );
		}

		return json_decode( $output, true );
	}
}
