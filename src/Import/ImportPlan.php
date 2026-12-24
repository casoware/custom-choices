<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;

/**
 * What the import would do, for a reviewer and as a file. The same source, decisions and store give the same bytes.
 * Making a plan changes nothing.
 */
final readonly class ImportPlan {
	/** Of the file. One more when its meaning changes. */
	public const VERSION = 1;

	/** What somebody has said about groups for many products. */
	public const SCOPES = array( self::UNKNOWN, self::EMPTY, self::SUPPLIED );

	/** Nobody has looked. The prices of a host may have a second owner, so nothing can be switched. */
	public const UNKNOWN = 'unknown';

	/** There are none. */
	public const EMPTY = 'confirmed_empty';

	/** There are some. A host that gets one cannot be switched. */
	public const SUPPLIED = 'supplied';

	/**
	 * @param array<string, mixed> $shop         Currency, decimals and whether prices contain tax.
	 * @param string               $scope        One of SCOPES.
	 * @param int                  $global_count Groups for many products that are in the store.
	 * @param list<PlannedHost>    $hosts        By product ID.
	 * @param int                  $total        Products with dropdowns in the source. More than hosts when only some were asked for.
	 */
	public function __construct(
		public string $source_format,
		public string $source_name,
		public string $source_digest,
		public array $shop,
		public string $scope,
		public int $global_count,
		public array $hosts,
		public int $total,
	) {}

	public function host( int $id ): ?PlannedHost {
		return array_column( $this->hosts, null, 'id' )[ $id ] ?? null;
	}

	/**
	 * @return list<PlannedHost>
	 */
	public function in_state( string $state ): array {
		return array_values( array_filter( $this->hosts, static fn( PlannedHost $host ): bool => $state === $host->state ) );
	}

	/**
	 * Of the source as a whole, then of every host.
	 *
	 * @return list<Problem>
	 */
	public function issues(): array {
		return array( ...self::scope_problems( $this->scope, $this->global_count ), ...array_merge( ...array_column( $this->hosts, 'problems' ) ) );
	}

	/**
	 * Why the declared scope does not allow a switch.
	 *
	 * @return list<Problem>
	 */
	public static function scope_problems( string $scope, int $global_count ): array {
		$reason = match ( true ) {
			self::UNKNOWN === $scope                   => 'scope_unknown',
			self::EMPTY === $scope && $global_count > 0 => 'scope_contradicted',
			default                                    => null,
		};

		return null === $reason ? array() : array( new Problem( IssueCode::OwnerConflict, '', $reason, is_blocking: false ) );
	}

	public function to_json(): string {
		$plan = array(
			'format'      => 'casoware-custom-choices/import-plan',
			'version'     => self::VERSION,
			'source'      => array(
				'format' => $this->source_format,
				'name'   => $this->source_name,
				'digest' => $this->source_digest,
				'hosts'  => $this->total,
			),
			'shop'        => $this->shop,
			'globalScope' => array(
				'declared' => $this->scope,
				'groups'   => $this->global_count,
				// Without the word that there is no other owner, equal prices prove nothing.
				'parity'   => array() === self::scope_problems( $this->scope, $this->global_count ),
			),
			'hosts'       => array_map( static fn( PlannedHost $host ): array => $host->to_array(), $this->hosts ),
			'issues'      => array_map( static fn( Problem $problem ): array => $problem->to_array(), $this->issues() ),
		);

		// Sorted by name first, so that nothing depends on the order in which this code was written.
		return wp_json_encode( Json::decode( Json::canonical( $plan ), null, 64 ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
	}
}
