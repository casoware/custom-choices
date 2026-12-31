<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use stdClass;

/**
 * An independent copy of a document: every ID in it is new, and everything that names one names the new one.
 *
 * The document may be unfinished. Whatever has another form than expected is copied as it is. Two parts with the same
 * ID have the same one in the copy too, and new IDs have the order of the old ones, because the order can decide which
 * of two offers counts.
 */
final class DefinitionCopy {
	private const LETTERS = '0123456789abcdefghijklmnopqrstuvwxyz';

	private const LENGTH = 12;

	/** How conditions and effects name a node. */
	private const REFERENCES = array( 'field', 'slot', 'count' );

	/** They can compare the answer of a field with one of its options. */
	private const COMPARISONS = array( 'eq', 'ne', 'in', 'contains' );

	/** @var array<string, string> New ID by old one, of nodes and roles: a field may give its own ID to its product. */
	private array $names = array();

	/** @var array<string, string> Of rules. */
	private array $rules = array();

	/** @var array<string, array<string, string>> Of options, by the old ID of their field. */
	private array $options = array();

	/** @var array<string, true> Old IDs of nodes for which several products can be chosen. */
	private array $multiple = array();

	private readonly string $id;

	private readonly string $old_id;

	private function __construct( private readonly stdClass $document ) {
		$this->old_id = is_string( $document->id ?? null ) ? $document->id : '';
		$this->id     = self::ids( 'd_', array( $this->old_id ) )[ $this->old_id ];

		$nodes = array();
		$roles = array();
		self::collect( $document->nodes ?? null, $nodes, $roles );

		$ids         = array_column( $nodes, 'id' );
		$this->names = self::ids( 'n_', $ids ) + self::ids( 'b_', $roles );
		$this->rules = self::ids( 'r_', array_column( self::objects( $document->rules ?? null ), 'id' ) );

		foreach ( $nodes as $node ) {
			if ( ! is_string( $node->id ?? null ) ) {
				continue;
			}

			$this->options[ $node->id ] = ( $this->options[ $node->id ] ?? array() ) + self::ids( 'o_', array_column( self::objects( $node->options ?? null ), 'id' ) );

			if ( 'box' === ( $node->kind ?? null ) || ( is_int( $node->select->max ?? null ) && $node->select->max > 1 ) ) {
				$this->multiple[ $node->id ] = true;
			}
		}
	}

	/**
	 * @return string JSON of a definition that was never published.
	 * @throws InvalidInput When the text is no document.
	 */
	public static function of( string $json ): string {
		$document = Json::decode( $json, null, DefinitionReader::MAX_DEPTH );

		if ( ! $document instanceof stdClass ) {
			InvalidInput::refuse( IssueCode::MalformedInput );
		}

		return ( new self( $document ) )->json();
	}

	private function json(): string {
		$document           = $this->document;
		$document->id       = $this->id;
		$document->revision = 1;

		// Only a definition that replaces itself, which cannot be published, names the old ID here.
		if ( isset( $document->replaces ) && $document->replaces === $this->old_id ) {
			$document->replaces = $this->id;
		}

		$this->nodes( $document->nodes ?? null );

		foreach ( self::objects( $document->rules ?? null ) as $rule ) {
			self::rename( $rule, 'id', $this->rules );
			$this->predicate( $rule->when ?? null );

			foreach ( self::objects( $rule->then ?? null ) as $effect ) {
				foreach ( get_object_vars( $effect ) as $target ) {
					$this->operand( $target );
				}
			}
		}

		$this->example( $document->example ?? null );
		$this->translations( $document->translations ?? null );

		return (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private function nodes( mixed $nodes ): void {
		foreach ( self::objects( $nodes ) as $node ) {
			$options = $this->options_of( $node->id ?? null );

			if ( isset( $node->default ) ) {
				$node->default = self::renamed( $node->default, $options );
			}

			self::rename( $node, 'relativeTo', $options );

			self::rename( $node, 'id', $this->names );
			$this->roles( $node->bindings ?? null );

			foreach ( self::objects( $node->options ?? null ) as $option ) {
				self::rename( $option, 'id', $options );
				$this->roles( $option->bindings ?? null );
			}

			$this->nodes( $node->children ?? null );
		}
	}

	private function roles( mixed $bindings ): void {
		foreach ( self::objects( $bindings ) as $binding ) {
			self::rename( $binding, 'role', $this->names );
		}
	}

	private function predicate( mixed $predicate ): void {
		foreach ( $predicate instanceof stdClass ? get_object_vars( $predicate ) : array() as $operator => $value ) {
			if ( in_array( $operator, array( 'all', 'any' ), true ) ) {
				array_map( $this->predicate( ... ), self::objects( $value ) );
			} elseif ( 'not' === $operator ) {
				$this->predicate( $value );
			} elseif ( ! is_array( $value ) ) {
				$this->operand( $value );
			} else {
				$field = ( $value[0] ?? null ) instanceof stdClass ? $value[0]->field ?? null : null;

				if ( array_key_exists( 1, $value ) && in_array( $operator, self::COMPARISONS, true ) ) {
					$predicate->{$operator}[1] = self::renamed( $value[1], $this->options_of( $field ) );
				}

				$this->operand( $value[0] ?? null );
			}
		}
	}

	/** Anything that names a node, and perhaps an option of it. */
	private function operand( mixed $operand ): void {
		if ( ! $operand instanceof stdClass ) {
			return;
		}

		if ( isset( $operand->option ) ) {
			self::rename( $operand, 'option', $this->options_of( $operand->field ?? null ) );
		}

		foreach ( self::REFERENCES as $source ) {
			self::rename( $operand, $source, $this->names );
		}
	}

	/** The saved selection. */
	private function example( mixed $example ): void {
		if ( ! $example instanceof stdClass ) {
			return;
		}

		if ( is_string( $example->definitionRevision ?? null ) ) {
			$keys = array_map( fn( string $key ): string => strtok( $key, '@' ) === $this->old_id ? "{$this->id}@1" : $key, explode( '+', $example->definitionRevision ) );

			$example->definitionRevision = implode( '+', $keys );
		}

		$this->answers( $example );

		if ( ( $example->bindingAttributes ?? null ) instanceof stdClass ) {
			$example->bindingAttributes = (object) self::with_keys( get_object_vars( $example->bindingAttributes ), $this->path( ... ) );
		}

		foreach ( self::objects( $example->choices ?? null ) as $choice ) {
			$this->answers( $choice );

			if ( is_string( $choice->path ?? null ) ) {
				$choice->path = $this->path( $choice->path );
			}
		}
	}

	/** @param stdClass $part The selection, or a chosen product. */
	private function answers( stdClass $part ): void {
		if ( ! ( $part->answers ?? null ) instanceof stdClass ) {
			return;
		}

		$answers = array();

		foreach ( get_object_vars( $part->answers ) as $node => $answer ) {
			$answers[ $this->names[ $node ] ?? $node ] = self::renamed( $answer, $this->options_of( (string) $node ) );
		}

		$part->answers = (object) $answers;
	}

	/** An occurrence: nodes and at last perhaps a role. After a node with several products comes the ID of one choice. */
	private function path( string $path ): string {
		$parts       = array();
		$is_instance = false;

		foreach ( explode( '/', $path ) as $part ) {
			$parts[]     = $is_instance ? $part : $this->names[ $part ] ?? $part;
			$is_instance = ! $is_instance && isset( $this->multiple[ $part ] );
		}

		return implode( '/', $parts );
	}

	/** See Definition::in_locale() for the keys. */
	private function translations( mixed $locales ): void {
		foreach ( $locales instanceof stdClass ? get_object_vars( $locales ) : array() as $locale => $texts ) {
			if ( $texts instanceof stdClass ) {
				$locales->{$locale} = (object) self::with_keys( get_object_vars( $texts ), $this->text_key( ... ) );
			}
		}
	}

	private function text_key( string $key ): string {
		$parts = explode( '.', $key );

		if ( 3 === count( $parts ) && 'rules' === $parts[0] && 'reason' === $parts[2] ) {
			$parts[1] = $this->rules[ $parts[1] ] ?? $parts[1];
		} else {
			if ( 3 === count( $parts ) ) {
				$parts[1] = $this->options_of( $parts[0] )[ $parts[1] ] ?? $parts[1];
			}

			$parts[0] = $this->names[ $parts[0] ] ?? $parts[0];
		}

		return implode( '.', $parts );
	}

	/**
	 * @return array<string, string>
	 */
	private function options_of( mixed $node ): array {
		return is_string( $node ) ? $this->options[ $node ] ?? array() : array();
	}

	/**
	 * @param array<string, mixed>    $map
	 * @param callable(string): string $rename
	 * @return array<string, mixed>
	 */
	private static function with_keys( array $map, callable $rename ): array {
		return array_combine( array_map( static fn( string|int $key ): string => $rename( (string) $key ), array_keys( $map ) ), $map );
	}

	/**
	 * @param array<string, string> $ids New by old.
	 */
	private static function rename( stdClass $part, string $property, array $ids ): void {
		if ( isset( $part->{$property} ) ) {
			$part->{$property} = self::renamed( $part->{$property}, $ids );
		}
	}

	/**
	 * @param mixed                 $value An ID, a list of them, or something else that stays.
	 * @param array<string, string> $ids   New by old.
	 */
	private static function renamed( mixed $value, array $ids ): mixed {
		return is_array( $value ) ? array_map( static fn( mixed $one ): mixed => self::renamed( $one, $ids ), $value ) : ( is_string( $value ) ? $ids[ $value ] ?? $value : $value );
	}

	/**
	 * @param list<stdClass> $found
	 * @param list<mixed>    $roles
	 */
	private static function collect( mixed $nodes, array &$found, array &$roles ): void {
		foreach ( self::objects( $nodes ) as $node ) {
			$found[] = $node;
			array_push( $roles, ...array_column( self::objects( $node->bindings ?? null ), 'role' ) );

			foreach ( self::objects( $node->options ?? null ) as $option ) {
				array_push( $roles, ...array_column( self::objects( $option->bindings ?? null ), 'role' ) );
			}

			self::collect( $node->children ?? null, $found, $roles );
		}
	}

	/**
	 * New IDs in the order of the old ones.
	 *
	 * @param array<mixed> $old
	 * @return array<string, string> By old ID.
	 */
	private static function ids( string $prefix, array $old ): array {
		$old = array_values( array_unique( array_filter( $old, is_string( ... ) ) ) );
		$new = array();

		foreach ( $old as $_ ) {
			do {
				$id = $prefix;

				for ( $position = 0; $position < self::LENGTH; $position++ ) {
					$id .= self::LETTERS[ random_int( 0, strlen( self::LETTERS ) - 1 ) ];
				}
			} while ( isset( $new[ $id ] ) );

			$new[ $id ] = $id;
		}

		sort( $old, SORT_STRING );
		ksort( $new, SORT_STRING );

		return array() === $old ? array() : array_combine( $old, array_values( $new ) );
	}

	/**
	 * @return list<stdClass>
	 */
	private static function objects( mixed $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, static fn( mixed $one ): bool => $one instanceof stdClass ) ) : array();
	}
}
