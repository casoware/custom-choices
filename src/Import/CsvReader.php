<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Reads the product file of WooCommerce, only the columns with dropdowns.
 *
 * It reads the whole file before it says anything, and one malformed cell refuses the whole file: whoever repairs it
 * should not have to find out which half was taken. Nothing that a cell names is ever fetched.
 */
final class CsvReader {
	public const MAX_BYTES = 16777216;

	private const MAX_ROWS = 50000;

	private const BOM = "\u{FEFF}";

	/** The names of the metadata columns begin with a word that depends on the language, such as "Meta:". */
	private const GROUPS  = '_product_addons';
	private const OPT_OUT = '_product_addons_exclude_global';

	/** WooCommerce writes this before a cell that a spreadsheet would run as a formula. */
	private const PROTECTED_CELL = "/^'(?=[=+\\-@\\t\\r])/";

	private int $at = 0;

	private int $row = 0;

	private readonly int $length;

	private function __construct( private readonly string $text ) {
		$this->length = strlen( $text );
	}

	/**
	 * @return list<array{id: int, sku: string, text: string, excludes_global: bool, row: int}> Products with dropdowns.
	 * @throws Unreadable With row and column, when any part of the file is malformed.
	 */
	public static function read( string $text ): array {
		if ( strlen( $text ) > self::MAX_BYTES ) {
			Unreadable::because( 'file_too_long', error: IssueCode::LimitExceeded );
		}

		if ( ! mb_check_encoding( $text, 'UTF-8' ) || str_contains( $text, "\0" ) ) {
			Unreadable::because( 'encoding' );
		}

		return ( new self( str_starts_with( $text, self::BOM ) ? substr( $text, strlen( self::BOM ) ) : $text ) )->products();
	}

	/**
	 * @return list<array{id: int, sku: string, text: string, excludes_global: bool, row: int}>
	 */
	private function products(): array {
		$names   = $this->next() ?? Unreadable::because( 'empty_file' );
		$columns = self::columns( $names );
		$found   = array();
		$seen    = array();

		for ( $cells = $this->next(); null !== $cells; $cells = $this->next() ) {
			if ( count( $cells ) > count( $names ) ) {
				Unreadable::because( 'too_many_cells', '', $this->row );
			}

			$text = $cells[ $columns[ self::GROUPS ] ] ?? '';

			if ( '' === trim( $text ) ) {
				continue;
			}

			$id = trim( $cells[ $columns['id'] ] ?? '' );

			if ( 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) ) {
				Unreadable::because( 'bad_product_id', $names[ $columns['id'] ], $this->row );
			}

			if ( isset( $seen[ $id ] ) ) {
				Unreadable::because( 'repeated_product', $names[ $columns['id'] ], $this->row );
			}

			$seen[ $id ] = true;
			$found[]     = array(
				'id'              => (int) $id,
				'sku'             => null === $columns['sku'] ? '' : trim( (string) preg_replace( self::PROTECTED_CELL, '', $cells[ $columns['sku'] ] ?? '' ) ),
				'text'            => $text,
				'excludes_global' => null !== $columns[ self::OPT_OUT ] && '1' === trim( $cells[ $columns[ self::OPT_OUT ] ] ?? '' ),
				'row'             => $this->row,
			);
		}

		return $found;
	}

	/**
	 * @param list<string> $names The first row.
	 * @return array{id: int, sku: int|null, _product_addons: int, _product_addons_exclude_global: int|null}
	 */
	private static function columns( array $names ): array {
		$found = array();

		foreach ( $names as $index => $name ) {
			$key = 1 === preg_match( '/^[^:]*:\s*(' . self::OPT_OUT . '|' . self::GROUPS . ')$/D', trim( $name ), $meta ) ? $meta[1] : strtolower( trim( $name ) );

			if ( ! in_array( $key, array( 'id', 'sku', self::GROUPS, self::OPT_OUT ), true ) ) {
				continue;
			}

			if ( isset( $found[ $key ] ) ) {
				Unreadable::because( 'repeated_column', $name, 1 );
			}

			$found[ $key ] = $index;
		}

		return array(
			'id'          => $found['id'] ?? Unreadable::because( 'missing_column', 'ID', 1 ),
			'sku'         => $found['sku'] ?? null,
			self::GROUPS  => $found[ self::GROUPS ] ?? Unreadable::because( 'missing_column', 'Meta: ' . self::GROUPS, 1 ),
			self::OPT_OUT => $found[ self::OPT_OUT ] ?? null,
		);
	}

	/**
	 * The cells of the next row that is not empty.
	 *
	 * @return list<string>|null Null after the last one.
	 */
	private function next(): ?array {
		while ( $this->at < $this->length ) {
			if ( ++$this->row > self::MAX_ROWS ) {
				Unreadable::because( 'too_many_rows', '', $this->row, IssueCode::LimitExceeded );
			}

			$cells = array();

			do {
				$cells[]   = $this->cell();
				$more      = ',' === ( $this->text[ $this->at ] ?? '' );
				$this->at += $more ? 1 : 0;
			} while ( $more );

			if ( $this->at < $this->length ) {
				$this->at += "\r\n" === substr( $this->text, $this->at, 2 ) ? 2 : 1;
			}

			if ( array( '' ) !== $cells ) {
				return $cells;
			}
		}

		return null;
	}

	/** One cell. What follows it is a comma, the end of the line or the end of the file. */
	private function cell(): string {
		$is_quoted = '"' === ( $this->text[ $this->at ] ?? '' );

		if ( 1 !== preg_match( $is_quoted ? '/\G"((?:[^"]++|"")*+)"(?=[,\r\n]|\z)/' : '/\G([^",\r\n]*+)(?=[,\r\n]|\z)/', $this->text, $found, 0, $this->at ) ) {
			Unreadable::because( 'quotes', '', $this->row );
		}

		$this->at += strlen( $found[0] );

		return $is_quoted ? str_replace( '""', '"', $found[1] ) : $found[1];
	}
}
