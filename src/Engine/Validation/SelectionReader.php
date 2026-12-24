<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Validation;

use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Selection\Choice;
use JsonException;
use stdClass;

/**
 * Turns the JSON of a selection into a value object. It accepts what schemas/selection.schema.json accepts,
 * within the size limit.
 */
final class SelectionReader {
	public const MAX_BYTES = 65536;
	public const MAX_LINES = 100;

	/** The schema allows five levels; the rest only makes the report of a wrong type more precise. */
	public const MAX_DEPTH = 16;

	/**
	 * What schemas/selection.schema.json has to say about the selection.
	 *
	 * @param mixed $data Decoded JSON with objects as stdClass.
	 * @return list<Issue>
	 */
	public function schema_issues( mixed $data ): array {
		$issues = new Issues();
		$this->shape()->check( $data, '', $issues );

		return $issues->in_structure_order();
	}

	/**
	 * @param mixed $data Decoded JSON with objects as stdClass.
	 * @throws InvalidInput When it is not a selection.
	 */
	public function read( mixed $data ): Selection {
		$data = Json::normalize( $data );
		InvalidInput::throw_if( $this->schema_issues( $data ) );

		try {
			$canonical = Json::canonical( $data );
		} catch ( JsonException ) {
			InvalidInput::refuse( IssueCode::MalformedInput );
		}

		if ( strlen( $canonical ) > self::MAX_BYTES ) {
			InvalidInput::refuse( IssueCode::LimitExceeded );
		}

		return new Selection(
			$data->hostId,
			$data->variationId ?? null,
			self::map( $data->attributes ?? null ),
			$data->quantity,
			$data->definitionRevision,
			self::map( $data->answers ),
			array_map( self::map( ... ), self::map( $data->bindingAttributes ?? null ) ),
			array_map( $this->choice( ... ), $data->choices ),
			$canonical
		);
	}

	private function shape(): Shape {
		$id         = Shape::integer( 1 );
		$attributes = Shape::map_of( Shape::text() );
		$answers    = Shape::map_of( Shape::any_of( Shape::text(), Shape::boolean(), Shape::list_of( Shape::text() ) ) );
		$revision   = '[A-Za-z][A-Za-z0-9_-]{0,63}@[1-9][0-9]*';

		return Shape::object(
			array(
				'hostId'             => $id,
				'variationId'        => $id,
				'attributes'         => $attributes,
				'quantity'           => Shape::integer( 1 ),
				'definitionRevision' => Shape::text( "/^$revision(\\+$revision)*\$/D" ),
				'answers'            => $answers,
				'bindingAttributes'  => Shape::map_of( $attributes ),
				'choices'            => Shape::list_of(
					Shape::object(
						array(
							'path'        => Shape::text(),
							'productId'   => $id,
							'variationId' => $id,
							'attributes'  => $attributes,
							'units'       => Shape::integer( 1 ),
							'independent' => Shape::boolean(),
							'answers'     => $answers,
						),
						array( 'path', 'productId', 'units' )
					)
				),
			),
			array( 'hostId', 'quantity', 'definitionRevision', 'answers', 'choices' )
		);
	}

	private function choice( stdClass $data ): Choice {
		return new Choice( $data->path, $data->productId, $data->variationId ?? null, self::map( $data->attributes ?? null ), $data->units, $data->independent ?? null, self::map( $data->answers ?? null ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function map( ?stdClass $data ): array {
		return null === $data ? array() : get_object_vars( $data );
	}
}
