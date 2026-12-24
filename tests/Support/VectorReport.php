<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use ArrayObject;
use PHPUnit\Event\Application\Finished;
use PHPUnit\Event\Application\FinishedSubscriber;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Passed;
use PHPUnit\Event\Test\PassedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;
use stdClass;

/**
 * Names the vectors that passed below the result of PHPUnit, whose dots do not say what a run proved. A vector counts in
 * the tests that coverage.json lists for it, and not in one that only reads all vectors.
 */
final class VectorReport implements Extension {
	public function bootstrap( Configuration $configuration, Facade $facade, ParameterCollection $parameters ): void {
		/** @var ArrayObject<string, true> $passed */
		$passed  = new ArrayObject();
		$vectors = Vectors::read( 'coverage.json' )->vectors;

		$facade->registerSubscribers(
			new class( $passed, $vectors ) implements PassedSubscriber {
				/**
				 * @param ArrayObject<string, true> $passed  By ID.
				 * @param stdClass                  $vectors Of coverage.json.
				 */
				public function __construct(
					private readonly ArrayObject $passed,
					private readonly stdClass $vectors,
				) {}

				public function notify( Passed $event ): void {
					$test = $event->test();

					// A data set of a vector starts with its ID.
					if ( ! $test instanceof TestMethod || ! $test->testData()->hasDataFromDataProvider() || 1 !== preg_match( '/^[A-Z]\d\d\b/', (string) $test->testData()->dataFromDataProvider()->dataSetName(), $id ) ) {
						return;
					}

					foreach ( $this->vectors->{$id[0]}->tests ?? array() as $listed ) {
						if ( str_ends_with( "{$test->file()}::{$test->methodName()}", "/$listed" ) ) {
							$this->passed[ $id[0] ] = true;
						}
					}
				}
			},
			new class( $passed ) implements FinishedSubscriber {
				/**
				 * @param ArrayObject<string, true> $passed By ID.
				 */
				public function __construct( private readonly ArrayObject $passed ) {}

				public function notify( Finished $event ): void {
					$ids = array_keys( $this->passed->getArrayCopy() );
					sort( $ids );

					if ( array() !== $ids ) {
						fwrite( STDOUT, sprintf( "\nVectors that passed (%d): %s\n", count( $ids ), implode( ' ', $ids ) ) );
					}
				}
			}
		);
	}
}
