<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Import\GroupReader;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\StoreReader;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Support\Witness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** What the readers make of the metadata of products. */
#[Group( 'Q13' )]
final class ImportSourceTest extends StoreTestCase {
	public function test_a_group_keeps_everything_that_a_reviewer_needs(): void {
		$row  = Vectors::get( 'V21' )->legacy['groups'][0];
		$text = serialize( array( ImportStore::group( $row, array( 'min' => 0 ) ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As WordPress stores it.
		$host = GroupReader::host( 800, $text, true );

		$this->assertSame( array( 'serialized', hash( 'sha256', $text ), true, array() ), array( $host->format, $host->digest, $host->excludes_global, $host->problems ) );

		$group = $host->groups[0];
		$this->assertSame( array( '800/local/90000000000000027', '90000000000000027', 'Mounting hardware', 'select', true, 'What the lamp hangs on.', true, '0', 0 ), array( $group->key, $group->field_id, $group->name, $group->display, $group->is_required, $group->description, $group->shows_description, $group->raw_default, $group->default_index ) );
		$this->assertSame( array( array( 0, 'Base', '', true ), array( 1, 'Loose', '4.00', true ), array( 2, 'Old', '8.00', false ) ), array_map( static fn( $option ): array => array( $option->index, $option->label, $option->price, $option->is_visible ), $group->options ) );
		$this->assertSame( array( 'min', 'restrictions', 'title_format' ), $group->unknown, 'Nothing is left out silently.' );
	}

	/**
	 * @return array<string, array{array<string, mixed>, list<array{string, string, list<int>, bool}>}>
	 */
	public static function questionable(): array {
		$option = static fn( string $price, string $type = 'quantity_based', int $visible = 1 ): array => array(
			'label'      => 'One',
			'price'      => $price,
			'price_type' => $type,
			'visibility' => $visible,
		);
		$one    = static fn( array ...$options ): array => array( 'options' => array_values( $options ) );

		return array(
			'a percentage'                 => array( $one( $option( '0' ), $option( '10', 'percentage_based' ) ), array( array( 'unsupported_price_type', 'price_type', array( 1 ), true ) ) ),
			'a flat fee'                   => array( $one( $option( '10', 'flat_fee' ), $option( '5', 'flat_fee' ) ), array( array( 'unsupported_price_type', 'price_type', array( 0, 1 ), true ) ) ),
			'a type that nobody knows'     => array( $one( $option( '10', 'by_moon_phase' ) ), array( array( 'unsupported_price_type', 'price_type', array( 0 ), true ) ) ),
			'no type'                      => array( $one( $option( '10', '' ) ), array( array( 'unsupported_price_type', 'price_type', array( 0 ), true ) ) ),
			'a discount'                   => array( $one( $option( '-1.00' ) ), array( array( 'unsupported_price_type', 'negative_price', array( 0 ), true ) ) ),
			'a fraction of a cent'         => array( $one( $option( '1.005' ) ), array( array( 'unsupported_price_type', 'price_decimals', array( 0 ), true ) ) ),
			'more zeros than cents'        => array( $one( $option( '1.000' ) ), array() ),
			'free, whatever the type says' => array( $one( $option( '0.00', 'flat_fee' ), $option( '', 'percentage_based' ) ), array() ),
			'a hidden flat fee'            => array( $one( $option( '1' ), $option( '10', 'flat_fee', 0 ) ), array() ),
			'a default without an option'  => array( array( 'default' => '9' ), array( array( 'invalid_default', 'default_missing', array(), false ) ) ),
			'a default that is a text'     => array( array( 'default' => 'Base' ), array( array( 'invalid_default', 'default_missing', array(), false ) ) ),
			'no options'                   => array( array( 'options' => array() ), array( array( 'unsupported_field', 'no_options', array(), true ) ) ),
			'a text field'                 => array( array( 'type' => 'custom_text' ), array( array( 'unsupported_field', 'field_type', array(), true ) ) ),
			'an unknown display'           => array( array( 'display' => 'wheel' ), array( array( 'unsupported_field', 'field_display', array(), true ) ) ),
		);
	}

	/**
	 * @param array<string, mixed>                          $changes  Of the group.
	 * @param list<array{string, string, list<int>, bool}> $expected
	 */
	#[DataProvider( 'questionable' )]
	public function test_what_is_not_understood_is_said( array $changes, array $expected ): void {
		$group = ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][1], $changes );
		$host  = GroupReader::host( 850, (string) wp_json_encode( array( $group ) ), false );

		$this->assertSame( $expected, array_map( static fn( Problem $problem ): array => array( $problem->error->value, $problem->reason, $problem->options, $problem->is_blocking ), $host->problems ) );
	}

	/**
	 * @return array<string, array{mixed, string, string}> Metadata, reason and place.
	 */
	public static function malformed(): array {
		$group  = ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0] );
		$option = static fn( array $changes ): array => array( array( 'options' => array( $changes + array( 'label' => 'One' ) ) ) + $group );

		return array(
			'no ID'                       => array( array( array( 'id' => '' ) + $group ), 'missing_id', '[0].id' ),
			'an ID from a spreadsheet'    => array( array( array( 'id' => '9.0E+16' ) + $group ), 'truncated_id', '[0].id' ),
			'an ID that lost its digits'  => array( array( array( 'id' => 9.0e+16 ) + $group ), 'truncated_id', '[0].id' ),
			'a price with a comma'        => array( $option( array( 'price' => '4,00' ) ), 'bad_price', '[0].options[0].price' ),
			'a formula'                   => array( $option( array( 'price' => '[qty]*2' ) ), 'bad_price', '[0].options[0].price' ),
			'a label that is a list'      => array( $option( array( 'label' => array( 'One' ) ) ), 'not_a_text', '[0].options[0].label' ),
			'an option that is a text'    => array( array( array( 'options' => array( 'One' ) ) + $group ), 'not_an_option', '[0].options[0]' ),
			'options with a gap'          => array( array( array( 'options' => array( 1 => array( 'label' => 'One' ) ) ) + $group ), 'gap_in_options', '[0].options' ),
			'options by name'             => array( array( array( 'options' => array( 'one' => array( 'label' => 'One' ) ) ) + $group ), 'not_a_list', '[0].options' ),
			'required, perhaps'           => array( array( array( 'required' => 'maybe' ) + $group ), 'not_a_flag', '[0].required' ),
			'a group that is a text'      => array( array( 'group' ), 'not_a_group', '[0]' ),
			'one group instead of a list' => array( $group, 'not_a_list', '' ),
		);
	}

	#[DataProvider( 'malformed' )]
	public function test_malformed_metadata_stops_its_host_only( mixed $value, string $reason, string $place ): void {
		$text = serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As WordPress stores it.
		$host = GroupReader::host( 800, $text, false );

		$this->assertSame( array(), $host->groups, 'No half of it is imported.' );
		$this->assertSame( array( array( 'malformed_source', $reason, $place, '800', true ) ), array_map( static fn( Problem $problem ): array => array( $problem->error->value, $problem->reason, $problem->property, $problem->path, $problem->is_blocking ), $host->problems ) );

		// In a file the same is an error of the whole file.
		$this->expectException( Unreadable::class );
		GroupReader::host( 800, $text, false, '', 2, true );
	}

	public function test_the_same_field_twice_on_a_host_stops_it(): void {
		$group = ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0] );
		$host  = GroupReader::host( 800, (string) wp_json_encode( array( $group, array( 'id' => '2' ) + $group, $group ) ), false );

		$this->assertSame( array( array( 'duplicate_key', '800/local/90000000000000027' ) ), array_map( static fn( Problem $problem ): array => array( $problem->error->value, $problem->path ), $host->problems ) );
	}

	public function test_the_store_is_read_without_decoding_anything(): void {
		$legacy = Vectors::get( 'V21' )->legacy;
		$object = 'a:1:{i:0;' . Witness::text() . '}';
		ImportStore::put_all( $legacy );
		ImportStore::put( 810, $object );
		ImportStore::put( 820, 'a:0:{}' );
		ImportStore::put( 830, array( ImportStore::group( $legacy['groups'][0] ) ) );
		add_post_meta( 830, StoreReader::GROUPS, array( ImportStore::group( $legacy['groups'][1] ) ) );
		wp_cache_flush();
		Witness::$calls = array();

		$reader = new StoreReader( DefinitionStore::database() );
		$this->assertSame( array( 800, 810, 830, 850 ), $reader->ids(), 'An empty list is nothing to import.' );

		$hosts = $reader->hosts( array( 850, 800, 810, 820, 830 ) );
		$this->assertSame( array( 800, 810, 830, 850 ), array_keys( $hosts ) );
		$this->assertSame( hash( 'sha256', (string) ImportStore::raw( 800, StoreReader::GROUPS ) ), $hosts[800]->digest );
		$this->assertSame( array( 'object' ), array_column( $hosts[810]->problems, 'reason' ) );
		$this->assertSame( array( 'several_values' ), array_column( $hosts[830]->problems, 'reason' ), 'Nobody knows which of two values another plugin uses.' );
		$this->assertSame( array(), Witness::$calls );
	}
}
