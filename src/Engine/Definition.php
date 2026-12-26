<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Definition\Rule;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use stdClass;

/**
 * One revision of a definition. It can be read, which does not mean that it may be published: see Publication.
 */
final readonly class Definition {
	/**
	 * @param list<Target>                         $include
	 * @param list<Target>                         $exclude
	 * @param non-empty-list<Node>                 $nodes
	 * @param list<Rule>                           $rules
	 * @param string|null                          $replaces     ID of the wider definition that this one replaces.
	 * @param string|null                          $example      Canonical JSON of the saved selection.
	 * @param array<string, array<string, string>> $translations By locale, then by key such as `length.label`.
	 * @param string                               $canonical    The document as it was written, in canonical JSON.
	 */
	public function __construct(
		public string $id,
		public int $revision,
		public string $preset,
		public int $priority,
		public string $placement,
		public array $include,
		public array $exclude,
		public ?PackageRule $package,
		public array $nodes,
		public array $rules,
		public ?string $replaces,
		public ?string $example,
		public array $translations,
		private string $canonical,
	) {}

	/**
	 * @throws InvalidInput With every issue of the first level that has any: JSON, schema, meaning.
	 */
	public static function from_json( string $json, ?NodeKinds $kinds = null ): self {
		return self::from_data( Json::decode( $json, null, DefinitionReader::MAX_DEPTH ), $kinds );
	}

	/**
	 * @param mixed $data Decoded JSON with objects as stdClass.
	 * @throws InvalidInput When the document cannot be read.
	 */
	public static function from_data( mixed $data, ?NodeKinds $kinds = null ): self {
		return ( new DefinitionReader( $kinds ?? NodeKinds::built_in() ) )->read( $data );
	}

	/**
	 * How selections and revision sets name it: `id@revision`.
	 */
	public function key(): string {
		return "{$this->id}@{$this->revision}";
	}

	/** For which hosts it is in force. */
	public function scope(): Scope {
		return new Scope( $this->id, $this->revision, $this->priority, $this->include, $this->exclude, $this->replaces );
	}

	public function canonical_json(): string {
		return $this->canonical;
	}

	/**
	 * SHA-256 of the canonical JSON, so that spaces and the order of keys do not matter.
	 */
	public function content_hash(): string {
		return hash( 'sha256', $this->canonical );
	}

	/**
	 * The same definition with the texts of a locale. Keys are `node.label`, `node.help`, `node.placeholder`,
	 * `node.option.label`, `node.option.help` and `rule.reason`, with the IDs of the document. A text without a
	 * translation stays, and so do the hash and the canonical JSON.
	 *
	 * @param string $locale Such as `de_DE`.
	 */
	public function in_locale( string $locale ): self {
		$texts = $this->translations[ $locale ] ?? array();

		if ( array() === $texts ) {
			return $this;
		}

		$document = Json::decode( $this->canonical, null, DefinitionReader::MAX_DEPTH );
		self::translate_nodes( $document->nodes, $texts );

		foreach ( $document->rules as $rule ) {
			self::translate( $rule, "rules.{$rule->id}", array( 'reason' ), $texts );
		}

		return new self( ...array( 'canonical' => $this->canonical ) + get_object_vars( self::from_data( $document ) ) );
	}

	/**
	 * The same definition with other nodes and only these rules, to look at a part of it.
	 *
	 * @param non-empty-list<Node> $nodes
	 * @param list<Rule>           $rules
	 */
	public function with_nodes( array $nodes, array $rules = array() ): self {
		return new self(
			...array(
				'nodes' => $nodes,
				'rules' => $rules,
			) + get_object_vars( $this )
		);
	}

	/**
	 * Every node, each parent before its children, by its position in the document.
	 *
	 * @return array<string, Node>
	 */
	public function all_nodes(): array {
		return self::walk( $this->nodes, 'nodes' );
	}

	/**
	 * @param list<Node> $nodes
	 * @return array<string, Node>
	 */
	private static function walk( array $nodes, string $path ): array {
		$found = array();

		foreach ( $nodes as $index => $node ) {
			$found[ "$path/$index" ] = $node;
			$found                  += self::walk( $node->children(), "$path/$index/children" );
		}

		return $found;
	}

	/**
	 * @param list<stdClass>        $nodes
	 * @param array<string, string> $texts
	 */
	private static function translate_nodes( array $nodes, array $texts ): void {
		foreach ( $nodes as $node ) {
			self::translate( $node, $node->id, array( 'label', 'help', 'placeholder' ), $texts );

			foreach ( $node->options ?? array() as $option ) {
				self::translate( $option, "{$node->id}.{$option->id}", array( 'label', 'help' ), $texts );
			}

			self::translate_nodes( $node->children ?? array(), $texts );
		}
	}

	/**
	 * @param list<string>          $properties
	 * @param array<string, string> $texts
	 */
	private static function translate( stdClass $part, string $id, array $properties, array $texts ): void {
		foreach ( $properties as $property ) {
			// A text that the document does not have is not one that this kind of node can have.
			if ( isset( $part->{$property}, $texts[ "$id.$property" ] ) ) {
				$part->{$property} = $texts[ "$id.$property" ];
			}
		}
	}
}
