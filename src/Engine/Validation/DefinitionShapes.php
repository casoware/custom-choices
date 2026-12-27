<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\Definition\Fulfillment;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Outcome;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;
use Casoware\CustomChoices\Engine\IssueCode;
use stdClass;

/**
 * The shapes of a definition, on two levels. document() and what it contains accept exactly what
 * schemas/definition.schema.json accepts. The methods named usable_* also refuse combinations that the schema
 * cannot express and that have no meaning, such as a fixed price without an amount.
 */
final readonly class DefinitionShapes {
	public const SCHEMA_VERSION = 1;
	public const MAX_NODES      = 256;
	public const MAX_RULES      = 1024;

	/** The properties that say for which hosts a definition is in force. */
	public const SCOPE = array( 'id', 'revision', 'priority', 'targets', 'replaces' );

	private const MAX_COUNT = 1000000;

	private const PRICES_WITH_AMOUNT = array( PriceMode::Fixed, PriceMode::AmountOff );
	private const PRICES_WITH_BPS    = array( PriceMode::PercentOff, PriceMode::PercentPayable, PriceMode::PercentOfHost );

	public function __construct( private NodeKinds $kinds ) {}

	public function document(): Shape {
		return Shape::object(
			array(
				'schemaVersion' => Shape::one_of( array( self::SCHEMA_VERSION ) ),
				'id'            => $this->id(),
				'revision'      => Shape::integer( 1 ),
				'preset'        => Shape::one_of( array( 'fields', 'accessories', 'kit', 'guided' ) ),
				'priority'      => Shape::integer(),
				'placement'     => Shape::one_of( array( 'form', 'manual' ) ),
				'targets'       => $this->targets(),
				'package'       => Shape::object(
					array(
						'mode'          => Shape::one_of( array( 'host', 'assembled', 'loose', 'virtual' ) ),
						'weight'        => Shape::one_of( array( 'host', 'fixed', 'tare_plus_parts' ) ),
						'tareGrams'     => Shape::integer( 0 ),
						'fixedGrams'    => Shape::integer( 0 ),
						'lengthMm'      => Shape::integer( 1 ),
						'widthMm'       => Shape::integer( 1 ),
						'heightMm'      => Shape::integer( 1 ),
						'shippingClass' => Shape::integer( 1 ),
					),
					array( 'mode' )
				),
				'nodes'         => Shape::list_of( $this->node(), 1, self::MAX_NODES ),
				'rules'         => Shape::list_of( RuleShapes::rule(), 0, self::MAX_RULES ),
				'replaces'      => $this->id(),
				'example'       => Shape::map_of( null ),
				'translations'  => Shape::map_of( Shape::map_of( Shape::text() ) ),
			),
			array( 'schemaVersion', 'id', 'revision', 'preset', 'targets', 'nodes', 'rules' )
		);
	}

	/** The part of a document with the properties of SCOPE. */
	public function scope(): Shape {
		return Shape::object(
			array(
				'id'       => $this->id(),
				'revision' => Shape::integer( 1 ),
				'priority' => Shape::integer(),
				'targets'  => $this->targets(),
				'replaces' => $this->id(),
			),
			array( 'id', 'revision', 'targets' )
		);
	}

	public static function id(): Shape {
		return Shape::text( '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D' );
	}

	public function count(): Shape {
		return Shape::integer( 0, self::MAX_COUNT );
	}

	public function basis_points(): Shape {
		return Shape::integer( 0, self::MAX_COUNT );
	}

	/**
	 * @param list<string> $extra Further properties, each a count.
	 */
	public function range( array $extra = array() ): Shape {
		$names = array( 'min', 'max', ...$extra );

		return Shape::object( array_fill_keys( $names, $this->count() ), $names );
	}

	/**
	 * A node of any kind, with the properties of all kinds.
	 */
	public function node(): Shape {
		return Shape::object(
			array(
				'id'   => $this->id(),
				'kind' => Shape::one_of( $this->kinds->names() ),
				'type' => Shape::one_of( $this->kinds->types() ),
			) + $this->kinds->properties( $this ),
			array( 'id', 'kind' )
		);
	}

	/**
	 * A node of one kind, with only the properties of that kind.
	 *
	 * @param list<string>         $required  Required besides id and kind.
	 * @param array<string, Shape> $narrowed  Stricter shapes for some properties.
	 */
	public function node_of( NodeKind $kind, array $required, array $narrowed = array() ): Shape {
		$type = array() === $kind->types() ? array() : array( 'type' => Shape::one_of( $kind->types() ) );

		return Shape::object(
			array(
				'id'   => $this->id(),
				'kind' => Shape::one_of( array( $kind->kind() ) ),
			) + $type + array_replace( $kind->properties( $this ), $narrowed ),
			array( 'id', 'kind', ...array_keys( $type ), ...$required )
		);
	}

	/**
	 * Properties that every kind has.
	 *
	 * @return array<string, Shape>
	 */
	public function common(): array {
		return array(
			'label'   => Shape::text(),
			'help'    => Shape::text(),
			'visible' => Shape::boolean(),
		);
	}

	/**
	 * Properties of every field.
	 *
	 * @return array<string, Shape>
	 */
	public function field(): array {
		return $this->common() + array(
			'placeholder' => Shape::text(),
			'required'    => Shape::boolean(),
			'privacy'     => Shape::one_of( array( 'public', 'private' ) ),
			'shownAs'     => Shape::one_of( array( 'choice', 'item' ) ),
			'default'     => Shape::any_of( Shape::text(), Shape::boolean(), Shape::list_of( Shape::text() ), Shape::nothing() ),
		);
	}

	public function constraints(): Shape {
		return Shape::object( $this->constraint_properties() );
	}

	/**
	 * @param list<string> $names Constraints that the kind knows.
	 */
	public function usable_constraints( array $names ): Shape {
		return Shape::object( array_intersect_key( $this->constraint_properties(), array_flip( $names ) ) );
	}

	/**
	 * Properties of every node that offers products.
	 *
	 * @return array<string, Shape>
	 */
	public function product_node(): array {
		return $this->common() + array(
			'required'    => Shape::boolean(),
			'source'      => Shape::object( array( 'products' => Shape::list_of( $this->product_ref(), 1 ) ), array( 'products' ) ),
			'price'       => $this->price(),
			'link'        => $this->one_case( LinkMode::cases() ),
			'fulfillment' => $this->one_case( Fulfillment::cases() ),
		);
	}

	public function children(): Shape {
		return Shape::list_of( Shape::lazy( $this->node( ... ) ) );
	}

	public function unit_rule(): Shape {
		return Shape::object(
			array(
				'per'     => $this->one_case( array( UnitBasis::Host, UnitBasis::Group ) ),
				'min'     => $this->count(),
				'max'     => $this->count(),
				'step'    => Shape::integer( 1 ),
				'default' => $this->count(),
			),
			array( 'per', 'min', 'max', 'step', 'default' )
		);
	}

	public function incentive(): Shape {
		return Shape::object(
			array(
				'percentOffBps' => $this->basis_points(),
				'amountOff'     => Shape::integer( 0 ),
			)
		);
	}

	/**
	 * Exactly one kind of incentive.
	 */
	public function usable_incentive(): Shape {
		return $this->incentive()->also(
			static function ( stdClass $data, string $path, Issues $issues ): void {
				if ( 1 !== count( get_object_vars( $data ) ) ) {
					$issues->add( IssueCode::MalformedInput, $path );
				}
			}
		);
	}

	public function price(): Shape {
		return Shape::object(
			array(
				'mode'    => $this->one_case( PriceMode::cases() ),
				'amount'  => Shape::integer( 0 ),
				'basis'   => $this->one_case( PriceBasis::cases() ),
				'bps'     => $this->basis_points(),
				'saleCap' => Shape::boolean(),
			),
			array( 'mode' )
		);
	}

	/**
	 * The amount or the percentage is there exactly when the mode uses it.
	 */
	public function usable_price(): Shape {
		return $this->price()->also(
			static function ( stdClass $data, string $path, Issues $issues ): void {
				$mode = PriceMode::from( $data->mode );

				foreach ( array(
					'amount' => self::PRICES_WITH_AMOUNT,
					'bps'    => self::PRICES_WITH_BPS,
				) as $name => $modes ) {
					self::only_if( in_array( $mode, $modes, true ), $data, $name, $path, $issues );
				}
			}
		);
	}

	public function binding(): Shape {
		return $this->binding_with( $this->price() );
	}

	public function usable_binding(): Shape {
		return $this->binding_with( $this->usable_price() );
	}

	public function option(): Shape {
		return $this->option_with( $this->binding() );
	}

	/**
	 * Bindings are there exactly when the outcome says so.
	 */
	public function usable_option(): Shape {
		return $this->option_with( $this->usable_binding() )->also(
			static fn( stdClass $data, string $path, Issues $issues ) => self::only_if( Outcome::Bindings->value === $data->outcome, $data, 'bindings', $path, $issues )
		);
	}

	private function binding_with( Shape $price ): Shape {
		return Shape::object(
			array(
				'role'        => $this->id(),
				'productId'   => Shape::integer(),
				'variationId' => Shape::integer(),
				'attributes'  => $this->attributes(),
				'units'       => Shape::object(
					array(
						'per'   => $this->one_case( UnitBasis::cases() ),
						'count' => Shape::integer( 1 ),
					),
					array( 'per', 'count' )
				),
				'price'       => $price,
				'fulfillment' => $this->one_case( Fulfillment::cases() ),
			),
			array( 'role', 'productId', 'units', 'price', 'fulfillment' )
		);
	}

	private function option_with( Shape $binding ): Shape {
		return Shape::object(
			array(
				'id'          => $this->id(),
				'label'       => Shape::text(),
				'help'        => Shape::text(),
				'code'        => Shape::text(),
				'imageId'     => Shape::integer(),
				'color'       => Shape::text( '/^#[0-9a-f]{6}$/D' ),
				'visible'     => Shape::boolean(),
				'outcome'     => $this->one_case( Outcome::cases() ),
				'instruction' => Shape::text(),
				'bindings'    => Shape::list_of( $binding, 1 ),
			),
			array( 'id', 'label', 'outcome' )
		);
	}

	/**
	 * @return array<string, Shape>
	 */
	private function constraint_properties(): array {
		return array(
			'minGraphemes' => $this->count(),
			'maxGraphemes' => $this->count(),
			'charset'      => Shape::one_of( array( 'any', 'letters', 'digits', 'alphanumeric' ) ),
			'min'          => Shape::text(),
			'max'          => Shape::text(),
			'step'         => Shape::text(),
			'scale'        => Shape::integer( 0, 6 ),
			'minSelected'  => $this->count(),
			'maxSelected'  => $this->count(),
		);
	}

	private function targets(): Shape {
		$targets = Shape::list_of( $this->target() );

		return Shape::object(
			array(
				'include' => $targets,
				'exclude' => $targets,
			),
			array( 'include', 'exclude' )
		);
	}

	private function target(): Shape {
		return Shape::object(
			array(
				'productId'   => Shape::integer(),
				'variationId' => Shape::integer(),
				'category'    => Shape::integer(),
				'tag'         => Shape::integer(),
				'productType' => Shape::text(),
				'all'         => Shape::one_of( array( true ) ),
			)
		);
	}

	private function product_ref(): Shape {
		return Shape::object(
			array(
				'productId'   => Shape::integer(),
				'variationId' => Shape::integer(),
				'attributes'  => $this->attributes(),
			),
			array( 'productId' )
		);
	}

	private function attributes(): Shape {
		return Shape::map_of( Shape::any_of( Shape::text(), Shape::object( array( 'ask' => Shape::one_of( array( true ) ) ), array( 'ask' ) ) ) );
	}

	/**
	 * @param list<\BackedEnum> $cases
	 */
	private function one_case( array $cases ): Shape {
		return Shape::one_of( array_column( $cases, 'value' ) );
	}

	/**
	 * The property is there exactly when it is needed.
	 */
	public static function only_if( bool $needed, stdClass $data, string $name, string $path, Issues $issues ): void {
		if ( property_exists( $data, $name ) !== $needed ) {
			$issues->add( $needed ? IssueCode::MalformedInput : IssueCode::UnexpectedProperty, Shape::join( $path, $name ) );
		}
	}
}
