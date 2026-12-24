<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\DocumentBuilder;
use Casoware\CustomChoices\Import\GroupReader;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Storage\Leases;

/** The import of the running store, and dropdowns to put into it. All of them are synthetic. */
final class ImportStore {
	public const LEGACY = '_product_addons';
	public const BACKUP = '_cwchoice_import_backup';

	public static function open(): Importer {
		$database    = DefinitionStore::database();
		$definitions = DefinitionStore::open();
		$check       = new PublicationCheck( $database, new SnapshotBuilder( $database ), LiveCart::quotes(), new ActiveOwner( $database ) );

		return new Importer( $database, $definitions, new Publisher( $database, $definitions, $check ), new Leases() );
	}

	/**
	 * Rows of the vectors as products keep them. Reading the metadata again gives the same bytes.
	 *
	 * @param array<string, mixed> $row     One of `legacy.groups`, patches included.
	 * @param array<string, mixed> $changes Properties of the group to replace.
	 * @return array<string, mixed>
	 */
	public static function group( array $row, array $changes = array() ): array {
		return $changes + array(
			'name'               => 'Mounting hardware',
			'title_format'       => 'label',
			'description_enable' => 1,
			'description'        => 'What the lamp hangs on.',
			'type'               => 'multiple_choice',
			'display'            => 'select',
			'position'           => 0,
			'required'           => $row['required'] ? 1 : 0,
			'restrictions'       => 0,
			'default'            => '' === $row['default'] ? '' : (string) $row['default'],
			'options'            => array_map(
				static fn( array $option ): array => array(
					'label'      => $option[0],
					'price'      => $option[1],
					'image'      => '',
					'price_type' => $row['priceType'],
					'visibility' => $option[2],
				),
				$row['options']
			),
			'id'                 => $row['fieldId'],
		);
	}

	/**
	 * Give a host exactly these groups, as another plugin would store them.
	 *
	 * @param list<array<string, mixed>>|string $groups A string is stored byte by byte.
	 */
	public static function put( int $host_id, array|string $groups, bool $excludes_global = false ): void {
		delete_post_meta( $host_id, self::LEGACY );
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->postmeta,
			array(
				'post_id'    => $host_id,
				'meta_key'   => self::LEGACY, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value' => is_string( $groups ) ? $groups : serialize( $groups ), // phpcs:ignore WordPress.DB.SlowDBQuery, WordPress.PHP.DiscouragedPHPFunctions -- As WordPress does.
			)
		);
		wp_cache_delete( $host_id, 'post_meta' );

		if ( $excludes_global ) {
			update_post_meta( $host_id, '_product_addons_exclude_global', '1' );
		}
	}

	/**
	 * Put all hosts of a vector into the store.
	 *
	 * @param array<string, mixed> $legacy Of the vector.
	 */
	public static function put_all( array $legacy ): void {
		foreach ( $legacy['groups'] as $row ) {
			self::put( (int) $row['host'], array( self::group( $row ) ), true === ( $row['excludeGlobal'] ?? false ) );
		}
	}

	/** What the database holds, never a cached or decoded value. Null without a row. */
	public static function raw( int $host_id, string $key ): ?string {
		return $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT meta_value FROM {$GLOBALS['wpdb']->postmeta} WHERE post_id = %d AND meta_key = %s", $host_id, $key ) );
	}

	/**
	 * The reviewed mapping of the vectors: Base is an instruction, Loose is a clip, and the hidden option has none.
	 *
	 * @param array<string, mixed> $legacy
	 * @return array<array-key, array<int, Decision>> By field ID and option index.
	 */
	public static function mapping( array $legacy, string $host ): array {
		$mapping = array();

		foreach ( $legacy['groups'] as $row ) {
			foreach ( $row['host'] === $host ? $row['options'] : array() as $index => $option ) {
				$part = $legacy['approvedMapping'][ $option[0] ] ?? null;

				if ( null !== $part ) {
					$mapping[ $row['fieldId'] ][ $index ] = Decision::part( $option[0], $part['productId'], null, 'loose' );
				} elseif ( 'Base' === $option[0] ) {
					$mapping[ $row['fieldId'] ][ $index ] = Decision::base( $option[0] );
				}
			}
		}

		return $mapping;
	}

	/**
	 * Read the store, declare the scope and decide about every option as the vectors do.
	 *
	 * @param array<string, mixed> $legacy
	 */
	public static function review( array $legacy, ?string $scope = null ): Importer {
		$importer = self::open();
		$importer->use_store();
		$importer->declare_scope( $scope ?? $legacy['globalScope'] );

		foreach ( array_unique( array_column( $legacy['groups'], 'host' ) ) as $host ) {
			$importer->decide( (int) $host, self::mapping( $legacy, $host ) );
		}

		return $importer;
	}

	/** Review, approve and apply one host, ready to be activated. */
	public static function prepare( int $host_id ): Importer {
		$legacy   = Vectors::get( 'V21' )->legacy;
		$importer = self::review( $legacy );
		$importer->approve( array( $host_id => $importer->plan( array( $host_id ) )->host( $host_id )->digest ) );
		$importer->apply( array( $host_id ) );

		return $importer;
	}

	/**
	 * What a shopper sends for an imported product: the option at this index, or none.
	 *
	 * @param array<string, string> $attributes Of the variation.
	 */
	public static function selection( int $host_id, ?int $index, int $revision, int $quantity = 1, ?int $variation_id = null, array $attributes = array() ): string {
		$rows  = array_column( Vectors::get( 'V21' )->legacy['groups'], null, 'host' );
		$group = GroupReader::host( $host_id, (string) wp_json_encode( array( self::group( $rows[ (string) $host_id ] ) ) ), false )->groups[0];

		return Selection::of(
			$host_id,
			$variation_id,
			$attributes,
			$quantity,
			DocumentBuilder::key( $host_id ) . "@$revision",
			null === $index ? array() : array( DocumentBuilder::node_id( $group ) => DocumentBuilder::option_id( $group, $group->options[ $index ] ) ),
			array(),
			array()
		)->canonical_json();
	}
}
