<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Storage\StorageFailure;

/**
 * Which source is being reviewed, and what was declared about groups for many products. There is one at a time.
 *
 * Of a file only the cells with dropdowns are kept, in the database and never as a file that somebody could request.
 */
final readonly class WorkingImport {
	public const OPTION = 'cwchoice_import';

	/** Bytes of all cells with dropdowns together. */
	public const MAX_BYTES = 8388608;

	private const FORMAT = 1;

	/**
	 * @param string $format Source::STORE or Source::FILE.
	 * @param string $name   Of the file.
	 * @param string $digest Of the whole file.
	 * @param list<array{id: int, sku: string, text: string, excludes_global: bool, row: int}> $products Of the file.
	 * @param string $scope  One of ImportPlan::SCOPES.
	 */
	public function __construct(
		public string $format = Source::STORE,
		public string $name = '',
		public string $digest = '',
		public array $products = array(),
		public string $scope = ImportPlan::UNKNOWN,
	) {}

	public static function load(): self {
		$data = get_option( self::OPTION );

		if ( ! is_array( $data ) || self::FORMAT !== ( $data['version'] ?? null ) ) {
			return new self();
		}

		unset( $data['version'] );

		return new self( ...$data );
	}

	/**
	 * @throws StorageFailure When it is not there afterwards.
	 */
	public function save(): void {
		$data = array( 'version' => self::FORMAT ) + get_object_vars( $this );
		update_option( self::OPTION, $data, false );

		if ( get_option( self::OPTION ) !== $data ) {
			throw new StorageFailure( 'The source of the import was not stored.' );
		}
	}

	/** The same source with another scope. */
	public function with_scope( string $scope ): self {
		return new self( $this->format, $this->name, $this->digest, $this->products, in_array( $scope, ImportPlan::SCOPES, true ) ? $scope : ImportPlan::UNKNOWN );
	}
}
