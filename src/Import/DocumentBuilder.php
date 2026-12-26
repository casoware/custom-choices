<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ShopNumber;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Naming;
use stdClass;

/**
 * Writes the definition of a host from its dropdowns and the decisions about them. The same input gives the same
 * document, with the same IDs, so a second import finds what the first one made.
 */
final class DocumentBuilder {

	private const TYPES = array(
		'select'      => 'select',
		'radiobutton' => 'radio',
		'images'      => 'swatch',
	);

	/** The definition of a host. */
	public static function key( int $host_id ): string {
		return self::id( 'd', "host/$host_id" );
	}

	public static function node_id( SourceGroup $group ): string {
		return self::id( 'n', $group->key );
	}

	/** Position and label together, because both have to be right for a stored answer to mean the same. */
	public static function option_id( SourceGroup $group, SourceOption $option ): string {
		return self::id( 'o', "$group->key/$option->index/$option->label" );
	}

	/**
	 * A document for no product at all: a draft that somebody publishes by hand charges nobody. The switch adds the host.
	 *
	 * @param array<array-key, array<int, Decision>> $mapping By field ID and option index.
	 * @param array<int, FoundProduct>               $parts   Of the decisions, by product or variation.
	 */
	public static function build( SourceHost $host, array $mapping, int $decimals, array $parts ): stdClass {
		$roles = self::roles( $host, $mapping );
		$nodes = array();
		$rules = array();

		foreach ( $host->groups as $group ) {
			$decisions = $mapping[ $group->field_id ] ?? array();
			$nodes[]   = self::node( $group, $decisions, $roles[ $group->key ], $decimals, $parts );

			foreach ( self::asking( $group, $decisions ) as $index ) {
				$option  = $group->options[ $index ];
				$nodes[] = self::next( $group, $option, $decisions[ $index ], $decimals, $parts );
				$rules[] = self::rule( $group, $option );
			}
		}

		return (object) array(
			'schemaVersion' => DefinitionShapes::SCHEMA_VERSION,
			'id'            => self::key( $host->id ),
			'preset'        => 'fields',
			'targets'       => self::targets( null ),
			'nodes'         => $nodes,
			'rules'         => $rules,
		);
	}

	/**
	 * Dropdown and option from which each node of the document was written. The option is null for the dropdown itself.
	 *
	 * @param array<array-key, array<int, Decision>> $mapping By field ID and option index.
	 * @return list<array{SourceGroup, int|null}>
	 */
	public static function origins( SourceHost $host, array $mapping ): array {
		return array_merge( ...array_map( static fn( SourceGroup $group ): array => array( array( $group, null ), ...array_map( static fn( int $index ): array => array( $group, $index ), self::asking( $group, $mapping[ $group->field_id ] ?? array() ) ) ), $host->groups ) );
	}

	/**
	 * Options that let the shopper choose a variation. Nobody can choose a hidden one, so nothing follows it.
	 *
	 * @param array<int, Decision> $decisions
	 * @return list<int>
	 */
	private static function asking( SourceGroup $group, array $decisions ): array {
		return array_values( array_filter( array_column( $group->options, 'index' ), static fn( int $index ): bool => $group->options[ $index ]->is_visible && array() !== ( $decisions[ $index ]->variations ?? array() ) ) );
	}

	/** The choice of a variation that comes after an option. */
	public static function next_id( SourceGroup $group, SourceOption $option ): string {
		return self::id( 'n', self::after( $group, $option ) );
	}

	public static function next_option_id( SourceGroup $group, SourceOption $option, int $variation_id ): string {
		return self::id( 'o', self::after( $group, $option ) . "/$variation_id" );
	}

	/** What the chosen variation is called in a build. */
	public static function next_role( SourceGroup $group, SourceOption $option ): string {
		return self::id( 'b', self::after( $group, $option ) );
	}

	private static function after( SourceGroup $group, SourceOption $option ): string {
		return "$group->key/$option->index/$option->label/variation";
	}

	/**
	 * What the products of each dropdown are called in a build.
	 *
	 * @param array<array-key, array<int, Decision>> $mapping By field ID and option index.
	 * @return array<string, string> By key of the group.
	 */
	public static function roles( SourceHost $host, array $mapping ): array {
		$first = null;
		$roles = array();

		// A role is unique in a build, but only one option of a dropdown is in force, so its options can share one. The
		// first dropdown keeps the word that every one had when only one could add a product.
		foreach ( $host->groups as $group ) {
			if ( array() !== array_filter( $mapping[ $group->field_id ] ?? array(), static fn( Decision $decision ): bool => Decision::PART === $decision->use ) ) {
				$first ??= $group->key;
			}

			$roles[ $group->key ] = $group->key === $first ? Naming::IMPORTED_ROLE : self::id( 'b', $group->key );
		}

		return $roles;
	}

	/**
	 * The same document for one product, or for none.
	 */
	public static function with_host( stdClass $document, ?int $host_id ): stdClass {
		$copy          = clone $document;
		$copy->targets = self::targets( $host_id );

		return $copy;
	}

	/** The text of a label or description without markup, which definitions do not have. */
	public static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	private static function targets( ?int $host_id ): stdClass {
		return (object) array(
			'include' => null === $host_id ? array() : array( (object) array( 'productId' => $host_id ) ),
			'exclude' => array(),
		);
	}

	/**
	 * @param array<int, Decision>     $decisions
	 * @param array<int, FoundProduct> $parts See build().
	 */
	private static function node( SourceGroup $group, array $decisions, string $role, int $decimals, array $parts ): stdClass {
		$images = array();

		foreach ( 'select' === $group->display ? array() : $group->options as $option ) {
			if ( wp_attachment_is_image( (int) $option->image ) ) {
				$images[ $option->index ] = (int) $option->image;
			}
		}

		$type = self::TYPES[ $group->display ] ?? 'select';
		$node = array(
			'id'       => self::node_id( $group ),
			'kind'     => 'field',
			// Without its pictures a grid of them says less than a list.
			'type'     => 'swatch' === $type && count( $images ) < count( $group->options ) ? 'radio' : $type,
			'label'    => self::plain( $group->name ),
			'required' => $group->is_required,
			'options'  => array_map( static fn( SourceOption $option ): stdClass => self::option( $group, $option, $decisions[ $option->index ] ?? null, $role, $images[ $option->index ] ?? null, $decimals, $parts ), $group->options ),
		);

		if ( $group->shows_description && '' !== self::plain( $group->description ) ) {
			$node['help'] = self::plain( $group->description );
		}

		if ( '' !== self::plain( $group->placeholder ) ) {
			$node['placeholder'] = self::plain( $group->placeholder );
		}

		if ( null !== $group->default_index ) {
			$node['default'] = self::option_id( $group, $group->options[ $group->default_index ] );
		}

		return (object) $node;
	}

	/**
	 * @param array<int, FoundProduct> $parts See build().
	 */
	private static function option( SourceGroup $group, SourceOption $option, ?Decision $decision, string $role, ?int $image_id, int $decimals, array $parts ): stdClass {
		$label = self::plain( $option->label );
		$data  = array(
			'id'      => self::option_id( $group, $option ),
			'label'   => $label,
			'outcome' => match ( $decision?->use ) {
				Decision::BASE => 'base',
				// The products of a family are in the choice after it.
				Decision::PART => array() === $decision->variations ? 'bindings' : 'none',
				default        => 'none',
			},
		);

		if ( ! $option->is_visible ) {
			$data['visible'] = false;
		}

		if ( null !== $image_id ) {
			$data['imageId'] = $image_id;
		}

		if ( Decision::BASE === $decision?->use ) {
			$data['instruction'] = $label;
		}

		if ( Decision::PART === $decision?->use && array() === $decision->variations ) {
			$data['bindings'] = array( self::binding( $role, $option, $decision, $decision->variation_id, $decimals, $parts ) );
		}

		return (object) $data;
	}

	/**
	 * What an answer adds to the build.
	 *
	 * @param array<int, FoundProduct> $parts See build().
	 */
	private static function binding( string $role, SourceOption $option, Decision $decision, ?int $variation_id, int $decimals, array $parts ): stdClass {
		$amount = ShopNumber::amount( $decision->price ?? $option->price, $decimals ) ?? 0;

		return (object) (
			array(
				'role'        => $role,
				'productId'   => $decision->product_id,
				'units'       => (object) array(
					'per'   => 'host',
					'count' => 1,
				),
				'price'       => (object) ( $amount > 0 ? array(
					'mode'   => 'fixed',
					'amount' => $amount,
				) : array( 'mode' => 'included' ) ),
				'fulfillment' => $decision->fulfillment,
			) + ( null === $variation_id ? array() : array(
				'variationId' => $variation_id,
				// What the variation says is settled. For the others it takes any value, and the shopper chooses one.
				'attributes'  => (object) array_map( static fn( ?string $value ): string|stdClass => $value ?? (object) array( 'ask' => true ), $parts[ $variation_id ]->product->attributes ?? array() ),
			) )
		);
	}

	/**
	 * A choice among the variations of a product, for the amount of the option before it.
	 *
	 * @param array<int, FoundProduct> $parts See build().
	 */
	private static function next( SourceGroup $group, SourceOption $option, Decision $decision, int $decimals, array $parts ): stdClass {
		return (object) array(
			'id'       => self::next_id( $group, $option ),
			'kind'     => 'field',
			'type'     => 'select',
			'label'    => Family::question( $parts[ $decision->variations[0] ] ),
			'required' => true,
			'options'  => array_map(
				static fn( int $id ): stdClass => (object) array(
					'id'       => self::next_option_id( $group, $option, $id ),
					'label'    => Family::answer( $parts[ $id ] ),
					'outcome'  => 'bindings',
					'bindings' => array( self::binding( self::next_role( $group, $option ), $option, $decision, $id, $decimals, $parts ) ),
				),
				$decision->variations
			),
		);
	}

	/** The variation is asked for only while the option before it is chosen. */
	private static function rule( SourceGroup $group, SourceOption $option ): stdClass {
		$field = (object) array( 'field' => self::node_id( $group ) );

		return (object) array(
			'id'   => self::id( 'r', self::after( $group, $option ) ),
			'when' => (object) array(
				'any' => array(
					(object) array( 'isUnset' => $field ),
					(object) array( 'ne' => array( $field, self::option_id( $group, $option ) ) ),
				),
			),
			'then' => array( (object) array( 'hide' => (object) array( 'field' => self::next_id( $group, $option ) ) ) ),
		);
	}

	/** Opaque, and made from what it stands for. */
	private static function id( string $prefix, string $name ): string {
		return $prefix . '_' . substr( str_pad( base_convert( substr( hash( 'sha256', $name ), 0, 13 ), 16, 36 ), 11, '0', STR_PAD_LEFT ), 0, 11 );
	}
}
