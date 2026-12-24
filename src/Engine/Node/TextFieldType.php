<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Node;

use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Evaluation\Control;
use Casoware\CustomChoices\Engine\Evaluation\Showcase;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Validation\Issues;

final class TextFieldType extends BoundFieldType {
	protected const CONSTRAINTS = array( 'minGraphemes', 'maxGraphemes', 'charset' );

	/** White space, also the kinds without a width. */
	private const SPACE = '[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]';

	public function types(): array {
		return FieldNode::TEXT_TYPES;
	}

	/**
	 * Without space around it and with \n for every line break; nothing when no character of it can be seen.
	 * Everything else is the shopper's.
	 */
	public function normalize( Node $node, string|bool|array $given ): string|bool|array|null {
		if ( ! is_string( $given ) ) {
			return $given;
		}

		$edges = '/^' . self::SPACE . '++|(?<!' . self::SPACE . ')' . self::SPACE . '++$/Du';
		$text  = preg_replace( array( '/\r\n?|[\x{85}\x{2028}\x{2029}]/u', $edges ), array( "\n", '' ), $given ) ?? $given;

		return 1 === preg_match( '/^[\s\p{Z}\p{Cf}]*+$/Du', $text ) ? null : $text;
	}

	public function describe( Control $control, Showcase $showcase ): Description {
		$limits      = self::field_of( $control )->constraints;
		$description = parent::describe( $control, $showcase );

		return new Description(
			$description->details + array(
				'minGraphemes' => $limits->min_graphemes,
				'maxGraphemes' => $limits->max_graphemes,
				'charset'      => $limits->charset,
			),
			$description->answer
		);
	}

	protected function check_constraints( FieldNode $node, string $path, Issues $issues ): void {
		if ( self::is_empty_range( $node->constraints->min_graphemes, $node->constraints->max_graphemes ) || 0 === $node->constraints->max_graphemes ) {
			$issues->add( IssueCode::Unreachable, "$path/constraints/maxGraphemes" );
		}
	}
}
