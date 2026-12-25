<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\NotAllowed;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Storage\Refused;
use Throwable;
use WP_CLI;

/** Runs a command: one JSON document on the standard output, whatever happens, and an exit code that says how it went. */
final class Runner {
	/** What somebody else did in the meantime, or is doing. */
	private const CONFLICTS = array( IssueCode::StaleRevision, IssueCode::SourceChanged, IssueCode::LeaseBusy, IssueCode::CartConflict, IssueCode::OwnerConflict, IssueCode::DuplicateKey );

	/**
	 * @param callable(): array<string, mixed> $command
	 */
	public static function run( callable $command ): void {
		try {
			self::write( $command() );
		} catch ( Throwable $error ) {
			$stop = self::stop( $error );
			self::write(
				array(
					'error'   => $stop->error,
					'message' => $stop->getMessage(),
				) + $stop->data
			);
			WP_CLI::halt( $stop->exit );
		}
	}

	private static function stop( Throwable $error ): Stop {
		return match ( true ) {
			$error instanceof Stop          => $error,
			$error instanceof InvalidInput  => new Stop( Stop::INVALID, $error->issues[0]->error->value, 'The input is not valid.', array( 'issues' => self::issues( $error->issues ) ) ),
			$error instanceof UnfitProducts => new Stop(
				Stop::INVALID,
				$error->problems[0]->issue->error->value,
				'Products of the store do not fit.',
				array(
					'issues'   => self::issues( $error->issues ),
					'problems' => self::problems( $error->problems ),
				)
			),
			$error instanceof Unreadable    => new Stop(
				Stop::INVALID,
				$error->error->value,
				'The file cannot be read.',
				array(
					'reason'   => $error->reason,
					'property' => $error->property,
					'row'      => $error->row,
				)
			),
			$error instanceof ImportRefused => new Stop( self::code( ...array_column( $error->problems, 'error' ) ), $error->problems[0]->error->value, 'Nothing was changed.', array( 'issues' => array_map( static fn( Problem $problem ): array => $problem->to_array(), $error->problems ) ) ),
			$error instanceof Refused       => new Stop( self::code( $error->error ), $error->error->value, IssueCode::InvalidReference === $error->error ? 'Nothing was changed. What the command names does not exist.' : 'Nothing was changed, because it is not as you expect it, or somebody else is working on it.' ),
			$error instanceof NotAllowed    => new Stop( Stop::FAILURE, 'not_allowed', 'This command needs a user who may do that. Name one with --user=<login>.' ),
			default                         => new Stop( Stop::FAILURE, 'failure', $error->getMessage() ),
		};
	}

	/**
	 * @param list<Issue> $issues
	 * @return list<array<string, mixed>>
	 */
	public static function issues( array $issues ): array {
		return array_map( static fn( Issue $issue ): array => $issue->to_array(), $issues );
	}

	/**
	 * @param list<ProductProblem> $problems
	 * @return list<array<string, mixed>>
	 */
	public static function problems( array $problems ): array {
		return array_map( static fn( ProductProblem $problem ): array => array( 'product' => $problem->product_id ) + $problem->issue->to_array(), $problems );
	}

	/** Where somebody waits for a long command. */
	public static function progress( int $done, int $total ): void {
		fwrite( STDERR, "$done/$total\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Not a file.
	}

	private static function code( IssueCode ...$errors ): int {
		return match ( true ) {
			in_array( IssueCode::CommitFailed, $errors, true ) => Stop::FAILURE,
			array() === array_filter( $errors, static fn( IssueCode $error ): bool => ! in_array( $error, self::CONFLICTS, true ) ) => Stop::CONFLICT,
			default                                            => Stop::INVALID,
		};
	}

	/**
	 * @param array<string, mixed> $answer
	 */
	private static function write( array $answer ): void {
		WP_CLI::line( (string) wp_json_encode( $answer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}
