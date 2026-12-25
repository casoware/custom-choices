<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use Casoware\CustomChoices\Storage\References;

/** Commands about the index that tells for which products a definition is. */
final readonly class IndexCommands {
	public function __construct( private References $references ) {}

	/**
	 * Compare the index with the published definitions.
	 *
	 * "damaged" has definitions whose published document was changed in the database. Their products cannot be bought
	 * until somebody publishes again. Nothing is changed.
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function status( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				Input::read( $arguments, $options );
				$found = $this->run( false );

				return array( 'current' => array() === $found['outdated'] && array() === $found['damaged'] ) + $found;
			}
		);
	}

	/**
	 * Build the index again where it differs from the published definitions.
	 *
	 * Needs --user with the right to manage choices. Ends with 1 when a definition is damaged, which this cannot repair.
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function rebuild( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				Input::read( $arguments, $options );
				Stop::without( Stop::MANAGE );
				$found  = $this->run( true );
				$answer = array(
					'rebuilt' => $found['outdated'],
					'damaged' => $found['damaged'],
				);

				return array() === $found['damaged'] ? $answer : throw new Stop( Stop::FAILURE, 'damaged', 'Publish the damaged definitions again, or roll them back.', $answer ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
			}
		);
	}

	/**
	 * @return array{outdated: list<string>, damaged: list<string>}
	 */
	private function run( bool $is_rebuild ): array {
		$outdated = array();
		$damaged  = array();
		$after    = 0;

		do {
			$report   = $is_rebuild ? $this->references->rebuild( $after ) : $this->references->check( $after );
			$outdated = array( ...$outdated, ...$report->outdated );
			$damaged  = array( ...$damaged, ...$report->damaged );
			$after    = $report->next;
		} while ( null !== $after );

		return array(
			'outdated' => $outdated,
			'damaged'  => $damaged,
		);
	}
}
