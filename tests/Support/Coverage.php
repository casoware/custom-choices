<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

/**
 * Compares the coverage manifest with the vectors and with the tests that exist.
 */
final class Coverage {
	private const MILESTONES = array( 'M0', 'M1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7' );

	/**
	 * @param array{finished: list<string>, vectors: array<string, array{milestone: string, tests: list<string>}>} $manifest
	 * @param list<string> $ids  Of all vectors.
	 * @param string       $root Folder that the paths of the tests start from.
	 * @return list<string>
	 */
	public static function problems( array $manifest, array $ids, string $root ): array {
		$problems = array();

		foreach ( array_diff( $ids, array_keys( $manifest['vectors'] ) ) as $id ) {
			$problems[] = "$id is missing";
		}

		foreach ( array_diff( $manifest['finished'], self::MILESTONES ) as $milestone ) {
			$problems[] = "$milestone is not a milestone";
		}

		foreach ( $manifest['vectors'] as $id => $entry ) {
			if ( ! in_array( $id, $ids, true ) ) {
				$problems[] = "$id is not a vector";
			}

			if ( ! in_array( $entry['milestone'], self::MILESTONES, true ) ) {
				$problems[] = "$id has no milestone";
			}

			if ( array() === $entry['tests'] && in_array( $entry['milestone'], $manifest['finished'], true ) ) {
				$problems[] = "$id has no test although {$entry['milestone']} is finished";
			}

			foreach ( $entry['tests'] as $test ) {
				if ( ! self::runs( $id, $test, $root ) ) {
					$problems[] = "$id is not run by $test";
				}
			}
		}

		return $problems;
	}

	/**
	 * Whether the test exists and either takes its data sets from the manifest or names the vector.
	 */
	private static function runs( string $id, string $test, string $root ): bool {
		$parts = explode( '::', $test );
		$file  = "$root/$parts[0]";

		if ( ! str_starts_with( $test, 'tests/' ) || ! is_file( $file ) ) {
			return false;
		}

		$code = (string) file_get_contents( $file );

		if ( str_ends_with( $file, '.php' ) && ( ! isset( $parts[1] ) || 1 !== preg_match( '/\bfunction ' . preg_quote( $parts[1], '/' ) . '\s*\(/', $code ) ) ) {
			return false;
		}

		return 1 === preg_match( "/\\b$id\\b/", $code ) || 1 === preg_match( '/for_test\(\s*[\'"]' . preg_quote( $test, '/' ) . '[\'"]/', $code );
	}
}
