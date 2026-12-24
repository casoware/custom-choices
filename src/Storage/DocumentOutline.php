<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use stdClass;

/**
 * What can be said about a document that may be unfinished, for lists and searches. It judges nothing, and whatever
 * has another form than expected is left out.
 */
final readonly class DocumentOutline {
	/**
	 * @param list<stdClass>              $include  Targets as in the document.
	 * @param list<stdClass>              $exclude
	 * @param Scope|null                  $scope    Null while the document does not say for which hosts it is.
	 * @param list<string>                $names    ID and label of every node.
	 * @param list<array{int, int|null}>  $products Product and variation of everything that the nodes offer or add.
	 */
	private function __construct(
		public array $include,
		public array $exclude,
		public ?Scope $scope,
		public array $names,
		public array $products,
	) {}

	/**
	 * @return self|null Null when the text is no document at all.
	 */
	public static function of( string $json ): ?self {
		try {
			$document = Json::decode( $json, null, DefinitionReader::MAX_DEPTH );
		} catch ( InvalidInput ) {
			return null;
		}

		if ( ! $document instanceof stdClass ) {
			return null;
		}

		$names    = array();
		$products = array();
		self::collect( $document->nodes ?? null, $names, $products );

		return new self( self::objects( $document->targets->include ?? null ), self::objects( $document->targets->exclude ?? null ), self::scope( $document ), $names, $products );
	}

	private static function scope( stdClass $document ): ?Scope {
		try {
			// Before the first publication the revision can be missing.
			return ( new DefinitionReader( NodeKinds::built_in() ) )->scope( (object) ( get_object_vars( $document ) + array( 'revision' => 1 ) ) );
		} catch ( InvalidInput ) {
			return null;
		}
	}

	/**
	 * @param list<string>               $names
	 * @param list<array{int, int|null}> $products
	 */
	private static function collect( mixed $nodes, array &$names, array &$products ): void {
		foreach ( self::objects( $nodes ) as $node ) {
			array_push( $names, ...array_values( array_filter( array( $node->id ?? null, $node->label ?? null ), is_string( ... ) ) ) );

			$offered = self::objects( $node->source->products ?? null );
			$added   = self::objects( $node->bindings ?? null );

			foreach ( self::objects( $node->options ?? null ) as $option ) {
				array_push( $added, ...self::objects( $option->bindings ?? null ) );
			}

			foreach ( array( ...$offered, ...$added ) as $product ) {
				if ( is_int( $product->productId ?? null ) ) {
					$products[] = array( $product->productId, is_int( $product->variationId ?? null ) ? $product->variationId : null );
				}
			}

			self::collect( $node->children ?? null, $names, $products );
		}
	}

	/**
	 * @return list<stdClass>
	 */
	private static function objects( mixed $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, static fn( mixed $one ): bool => $one instanceof stdClass ) ) : array();
	}
}
