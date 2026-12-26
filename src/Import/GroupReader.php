<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;

/**
 * Gives the groups in the metadata of a product a type. What is not understood is a problem of its host, never a guess.
 */
final class GroupReader {
	private const GROUP_KEYS  = array( 'id', 'name', 'type', 'display', 'required', 'description', 'description_enable', 'placeholder', 'default', 'options', 'position' );
	private const OPTION_KEYS = array( 'label', 'price', 'price_type', 'visibility', 'image' );

	/** The only type of field that is imported. */
	private const TYPE     = 'multiple_choice';
	private const DISPLAYS = array( 'select', 'radiobutton', 'images' );

	/**
	 * Settings of the other plugin that change nothing for a list of options, or are judged elsewhere in this class. For
	 * a list it charges the price of the chosen option only; the price of the field itself counts for other types.
	 */
	private const WITHOUT_EFFECT = array( 'adjust_price', 'price', 'price_type', 'restrictions', 'placeholder_enable', 'wc_booking_person_qty_multiplier', 'wc_booking_block_qty_multiplier' );

	/** What the other plugin stores when nobody has chosen anything. */
	private const DEFAULTS = array(
		'title_format'      => 'label',
		'restrictions_type' => 'any_text',
	);

	/** Settings that only count while a limit is switched on. */
	private const LIMITS = array( 'restrictions_type', 'min', 'max' );

	/** The only kind of charge that is imported: once for each unit of the host. */
	private const PRICE_TYPE = 'quantity_based';

	/**
	 * @param string   $sku       As a file has it.
	 * @param int|null $row       Of a file.
	 * @param bool     $is_strict Whether data without the right form is an error of the whole source.
	 * @throws Unreadable Only when it is strict.
	 */
	public static function host( int $host_id, string $text, bool $excludes_global, string $sku = '', ?int $row = null, bool $is_strict = false ): SourceHost {
		$groups   = array();
		$problems = array();
		$format   = '';
		$digest   = '';

		try {
			$value  = MetaValue::read( $text );
			$format = $value->format;
			$digest = $value->digest();

			// Removing a group from the middle leaves a gap, which does no harm: the order is what counts.
			if ( array() !== array_filter( $value->value, is_string( ... ), ARRAY_FILTER_USE_KEY ) ) {
				Unreadable::because( 'not_a_list' );
			}

			foreach ( array_values( $value->value ) as $index => $data ) {
				list( $group, $found ) = self::group( $host_id, $data, "[$index]" );

				$groups[] = $group;
				$problems = array( ...$problems, ...$found );
			}
		} catch ( Unreadable $error ) {
			if ( $is_strict ) {
				throw $error;
			}

			$groups   = array();
			$problems = array( Problem::of_unreadable( $error, (string) $host_id ) );
		}

		foreach ( array_filter( array_count_values( array_column( $groups, 'key' ) ), static fn( int $count ): bool => $count > 1 ) as $key => $count ) {
			$problems[] = new Problem( IssueCode::DuplicateKey, (string) $key, 'repeated_field' );
		}

		return new SourceHost( $host_id, $sku, $format, hash( 'sha256', $text ), $digest, $excludes_global, $row, $groups, $problems );
	}

	/**
	 * @return array{SourceGroup, list<Problem>}
	 */
	private static function group( int $host_id, mixed $data, string $at ): array {
		if ( ! is_array( $data ) ) {
			Unreadable::because( 'not_a_group', $at );
		}

		$id   = self::id( $data['id'] ?? null, "$at.id" );
		$key  = "$host_id/local/$id";
		$type = self::text( $data, 'type', $at );

		if ( self::TYPE !== $type ) {
			// Other fields have other properties, so nothing more is read.
			return array(
				new SourceGroup( $host_id, $id, self::text( $data, 'name', $at ), $type, false, '', false, '', '', null, array(), array() ),
				array( new Problem( IssueCode::UnsupportedField, $key, 'field_type', 'type' ) ),
			);
		}

		$options  = self::options( $data['options'] ?? array(), $at );
		$display  = self::text( $data, 'display', $at );
		$default  = self::text( $data, 'default', $at );
		$problems = self::price_problems( $options, $key );
		$index    = 1 === preg_match( '/^(0|[1-9][0-9]{0,5})$/D', $default ) ? (int) $default : null;
		$chosen   = null === $index ? null : $options[ $index ] ?? null;

		if ( ! in_array( $display, array( '', ...self::DISPLAYS ), true ) ) {
			$problems[] = new Problem( IssueCode::UnsupportedField, $key, 'field_display', 'display' );
		}

		if ( array() === $options ) {
			$problems[] = new Problem( IssueCode::UnsupportedField, $key, 'no_options', 'options' );
		}

		if ( '' === DocumentBuilder::plain( self::text( $data, 'name', $at ) ) ) {
			$problems[] = new Problem( IssueCode::UnsupportedField, $key, 'empty_name', 'name', is_blocking: false );
		}

		$unnamed = array_column( array_filter( $options, static fn( SourceOption $option ): bool => $option->is_visible && '' === DocumentBuilder::plain( $option->label ) ), 'index' );

		if ( array() !== $unnamed ) {
			$problems[] = new Problem( IssueCode::UnsupportedField, $key, 'empty_label', 'options', options: $unnamed, is_blocking: false );
		}

		if ( '' !== $default && true !== $chosen?->is_visible ) {
			$problems[] = new Problem( IssueCode::InvalidDefault, $key, null === $chosen ? 'default_missing' : 'default_hidden', 'default', options: null === $chosen ? array() : array( $chosen->index ), is_blocking: false );
			$chosen     = null;
		}

		return array(
			new SourceGroup(
				$host_id,
				$id,
				self::text( $data, 'name', $at ),
				'' === $display ? 'select' : $display,
				self::flag( $data, 'required', $at ),
				self::text( $data, 'description', $at ),
				self::flag( $data, 'description_enable', $at ),
				self::text( $data, 'placeholder', $at ),
				$default,
				$chosen?->index,
				$options,
				self::unknown( $data ),
				self::dropped( $data )
			),
			$problems,
		);
	}

	/**
	 * @return list<SourceOption>
	 */
	private static function options( mixed $data, string $at ): array {
		if ( ! is_array( $data ) || array() !== array_filter( $data, is_string( ... ), ARRAY_FILTER_USE_KEY ) ) {
			Unreadable::because( 'not_a_list', "$at.options" );
		}

		if ( ! array_is_list( $data ) ) {
			// The default names an option by its position, which a gap makes doubtful.
			Unreadable::because( 'gap_in_options', "$at.options" );
		}

		return array_map(
			static function ( mixed $option, int $index ) use ( $at ): SourceOption {
				$here = "$at.options[$index]";

				if ( ! is_array( $option ) ) {
					Unreadable::because( 'not_an_option', $here );
				}

				$price = trim( self::text( $option, 'price', $here ) );

				if ( 1 !== preg_match( '/^(?:-?(?:[0-9]{1,12}(?:\.[0-9]*)?|\.[0-9]+))?$/D', $price ) ) {
					Unreadable::because( 'bad_price', "$here.price" );
				}

				return new SourceOption(
					$index,
					self::text( $option, 'label', $here ),
					$price,
					self::text( $option, 'price_type', $here ),
					! in_array( $option['visibility'] ?? 1, array( 0, '0', false ), true ),
					self::text( $option, 'image', $here )
				);
			},
			$data,
			array_keys( $data )
		);
	}

	/**
	 * Charges that this plugin cannot reproduce. A free or hidden option charges nothing, whatever its type says.
	 *
	 * @param list<SourceOption> $options
	 * @return list<Problem> At most one for each reason.
	 */
	private static function price_problems( array $options, string $key ): array {
		$decimals = wc_get_price_decimals();
		$found    = array();

		foreach ( $options as $option ) {
			if ( ! $option->is_paid() || ! $option->is_visible ) {
				continue;
			}

			$reason = match ( true ) {
				str_starts_with( $option->price, '-' )                                           => 'negative_price',
				self::PRICE_TYPE !== $option->price_type                                         => 'price_type',
				strlen( rtrim( explode( '.', $option->price )[1] ?? '', '0' ) ) > $decimals      => 'price_decimals',
				default                                                                          => null,
			};

			if ( null !== $reason ) {
				$found[ $reason ][] = $option->index;
			}
		}

		return array_map( static fn( string $reason, array $indexes ): Problem => new Problem( IssueCode::UnsupportedPriceType, $key, $reason, 'options', options: $indexes ), array_keys( $found ), $found );
	}

	/** A spreadsheet turns a long number into 9.0E+16. What it was before is lost. */
	private static function id( mixed $value, string $at ): string {
		return match ( true ) {
			is_int( $value ) && $value >= 0                                                => (string) $value,
			is_string( $value ) && 1 === preg_match( '/^[0-9]{1,40}$/D', $value )          => $value,
			null === $value || '' === $value                                               => Unreadable::because( 'missing_id', $at ),
			default                                                                        => Unreadable::because( 'truncated_id', $at ),
		};
	}

	/**
	 * @param array<mixed> $data
	 */
	private static function text( array $data, string $name, string $at ): string {
		$value = $data[ $name ] ?? '';
		$value = false === $value ? '' : $value;

		return MetaValue::text( $value ) ?? Unreadable::because( 'not_a_text', "$at.$name" );
	}

	/**
	 * @param array<mixed> $data
	 */
	private static function flag( array $data, string $name, string $at ): bool {
		$value = $data[ $name ] ?? 0;

		return match ( true ) {
			in_array( $value, array( 1, '1', true, 'yes', 'on' ), true )      => true,
			in_array( $value, array( 0, '0', false, '', 'no', 'off' ), true ) => false,
			default                                                          => Unreadable::because( 'not_a_flag', "$at.$name" ),
		};
	}

	/**
	 * @param array<mixed> $data Of a group.
	 * @return list<string>
	 */
	private static function unknown( array $data ): array {
		$names = array_map( strval( ... ), array_keys( array_diff_key( $data, array_flip( self::GROUP_KEYS ) ) ) );

		foreach ( $data['options'] ?? array() as $option ) {
			foreach ( array_keys( array_diff_key( $option, array_flip( self::OPTION_KEYS ) ) ) as $name ) {
				$names[] = "options.$name";
			}
		}

		$names = array_values( array_unique( $names ) );
		sort( $names, SORT_STRING );

		return $names;
	}

	/**
	 * Settings that the import leaves out and that a shopper would notice, with their value as text.
	 *
	 * @param array<mixed> $data Of a group.
	 * @return array<string, string> By name; those of options start with `options.`.
	 */
	private static function dropped( array $data ): array {
		$found = array();

		foreach ( array_diff_key( $data, array_flip( array( ...self::GROUP_KEYS, ...self::WITHOUT_EFFECT ) ) ) as $name => $value ) {
			$is_off = in_array( $name, self::LIMITS, true ) && isset( $data['restrictions'] ) && '' === self::setting( $data['restrictions'] );
			$value  = self::setting( $value );

			if ( ! $is_off && '' !== $value && ( self::DEFAULTS[ $name ] ?? null ) !== $value ) {
				$found[ (string) $name ] = $value;
			}
		}

		// The import shows the text also when the other plugin does not.
		if ( isset( $data['placeholder_enable'] ) && '' === self::setting( $data['placeholder_enable'] ) && '' !== self::setting( $data['placeholder'] ?? '' ) ) {
			$found['placeholder_enable'] = self::setting( $data['placeholder'] );
		}

		foreach ( $data['options'] ?? array() as $option ) {
			foreach ( array_diff_key( $option, array_flip( self::OPTION_KEYS ) ) as $name => $value ) {
				$value = self::setting( $value );

				if ( '' !== $value ) {
					$found[ "options.$name" ] = implode( ', ', array_filter( array( $found[ "options.$name" ] ?? '', self::setting( $option['label'] ?? '' ) . ": $value" ) ) );
				}
			}
		}

		ksort( $found, SORT_STRING );

		return $found;
	}

	/** A value as text. Empty when it is one that switches nothing on. */
	private static function setting( mixed $value ): string {
		$text = is_scalar( $value ) ? trim( (string) $value ) : ( empty( $value ) ? '' : (string) wp_json_encode( $value ) );

		return in_array( strtolower( $text ), array( 'no', 'off', 'false' ), true ) || ( is_numeric( $text ) && 0.0 === (float) $text ) ? '' : $text;
	}
}
