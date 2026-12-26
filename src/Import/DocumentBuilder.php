<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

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
	 * @param array<array-key, array<int, Decision>> $mapping    By field ID and option index.
	 * @param array<int, array<string, string|null>>  $attributes Of the variations among the parts, by ID.
	 */
	public static function build( SourceHost $host, array $mapping, int $decimals, array $attributes ): stdClass {
		$roles = self::roles( $host, $mapping );

		return (object) array(
			'schemaVersion' => DefinitionShapes::SCHEMA_VERSION,
			'id'            => self::key( $host->id ),
			'preset'        => 'fields',
			'targets'       => self::targets( null ),
			'nodes'         => array_map( static fn( SourceGroup $group ): stdClass => self::node( $group, $mapping[ $group->field_id ] ?? array(), $roles[ $group->key ], $decimals, $attributes ), $host->groups ),
			'rules'         => array(),
		);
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
	 * @param array<int, Decision>                   $decisions
	 * @param array<int, array<string, string|null>> $attributes See build().
	 */
	private static function node( SourceGroup $group, array $decisions, string $role, int $decimals, array $attributes ): stdClass {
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
			'options'  => array_map( static fn( SourceOption $option ): stdClass => self::option( $group, $option, $decisions[ $option->index ] ?? null, $role, $images[ $option->index ] ?? null, $decimals, $attributes ), $group->options ),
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
	 * @param array<int, array<string, string|null>> $attributes See build().
	 */
	private static function option( SourceGroup $group, SourceOption $option, ?Decision $decision, string $role, ?int $image_id, int $decimals, array $attributes ): stdClass {
		$label = self::plain( $option->label );
		$data  = array(
			'id'      => self::option_id( $group, $option ),
			'label'   => $label,
			'outcome' => match ( $decision?->use ) {
				Decision::BASE => 'base',
				Decision::PART => 'bindings',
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

		if ( Decision::PART === $decision?->use ) {
			$amount           = ShopNumber::amount( $decision->price ?? $option->price, $decimals ) ?? 0;
			$data['bindings'] = array(
				(object) (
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
					) + ( null === $decision->variation_id ? array() : array(
						'variationId' => $decision->variation_id,
						// What the variation says is settled. For the others it takes any value, and the shopper chooses one.
						'attributes'  => (object) array_map( static fn( ?string $value ): string|stdClass => $value ?? (object) array( 'ask' => true ), $attributes[ $decision->variation_id ] ?? array() ),
					) )
				),
			);
		}

		return (object) $data;
	}

	/** Opaque, and made from what it stands for. */
	private static function id( string $prefix, string $name ): string {
		return $prefix . '_' . substr( str_pad( base_convert( substr( hash( 'sha256', $name ), 0, 13 ), 16, 36 ), 11, '0', STR_PAD_LEFT ), 0, 11 );
	}
}
