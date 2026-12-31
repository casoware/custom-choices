<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Storage\DefinitionCopy;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\VectorCatalog;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/** A copy has nothing in common with the original except what it does. */
final class DefinitionCopyTest extends StoreTestCase {
	/** Rules that compare options in every way, for the definition with every kind of node. */
	private const RULES = <<<'JSON'
	[
		{"id": "in", "when": {"all": [{"in": [{"field": "finish"}, ["plain", "polished"]]}, {"not": {"isSet": {"field": "notes"}}}]}, "then": [{"hide": {"field": "extras", "option": "engrave"}}], "reason": "in"},
		{"id": "contains", "when": {"any": [{"contains": [{"field": "extras"}, "card"]}, {"eq": [{"slot": "ends"}, 9]}]}, "then": [{"exclude": {"slot": "adapter", "products": [300]}}], "reason": "contains"},
		{"id": "ne", "when": {"ne": [{"field": "finish"}, "factory"]}, "then": [{"require": {"field": "name"}}], "reason": "ne"}
	]
	JSON;

	/** The answers of the workshop, with a product of its own path in every part of a selection. */
	private const WORKSHOP = <<<'JSON'
	{"hostId": 100, "variationId": 101, "attributes": {"pa_finish": "black"}, "quantity": 1, "definitionRevision": "workshop@4",
		"answers": {"name": "Alex", "cuts": "2", "finish": "polished", "extras": ["sleeve"], "tip": "5.00", "rush": true},
		"bindingAttributes": {"polish": {"pa_x": "y"}, "ends/a/marking": {"pa_x": "y"}},
		"choices": [
			{"path": "ends/a", "productId": 200, "variationId": 201, "attributes": {"pa_end": "left"}, "units": 1, "answers": {"mark": "A"}},
			{"path": "ends/ends", "productId": 203, "units": 1, "answers": {"mark": "B"}},
			{"path": "box/1", "productId": 200, "variationId": 202, "attributes": {"pa_end": "right"}, "units": 2},
			{"path": "adapter", "productId": 300, "units": 1}]}
	JSON;

	#[DataProvider( 'originals' )]
	public function test_a_copy_behaves_like_the_original( stdClass $document, stdClass $selection, CatalogSnapshot $catalog ): void {
		$document          = self::with_texts( $document );
		$selection         = Vectors::copy( $selection );
		$document->example = $selection;
		$original          = Definition::from_data( $document );
		$copy              = Definition::from_json( DefinitionCopy::of( Json::canonical( $document ) ) );

		// Every new ID stands where the old one was, and the two sets have nothing in common.
		$old = self::ids( $document );
		$new = self::ids( Json::decode( $copy->canonical_json(), null, 64 ) );
		$this->assertCount( count( $old ), $new );
		$this->assertSame( array(), array_intersect( $old, $new ) );
		$this->assertMatchesRegularExpression( '/^d_[0-9a-z]{12}$/', $copy->id );
		$this->assertSame( 1, $copy->revision );
		$names = array_combine( $new, $old );

		$codes = static fn( Definition $definition ): array => array_map( static fn( Issue $issue ): string => "{$issue->error->value} {$issue->path}", ( new Publication() )->check( $definition ) );
		$this->assertSame( $codes( $original ), $codes( $copy ) );

		$plans = array();

		foreach ( array( $original, $copy ) as $definition ) {
			$example = Json::decode( (string) $definition->example, null, 64 );
			$plan    = Workbench::evaluate( array( $definition->in_locale( 'de_DE' ) ), Selection::from_data( $example )->with_revisions( $definition->key() ), $catalog );
			$plans[] = self::sorted( array_diff_key( json_decode( strtr( Json::canonical( $plan->to_array() ), $definition === $copy ? $names : array() ), true ), array_flip( array( 'revision', 'contentHashes', 'planFingerprint', 'quoteFingerprint' ) ) ) );
			unset( $plans[ count( $plans ) - 1 ]['selection']['definitionRevision'] );
		}

		$this->assertSame( $plans[0], $plans[1] );

		if ( 'every kind of node' === $this->dataName() ) {
			$this->assertSame( array( true, 13 ), array( $plans[0]['valid'], count( $plans[0]['lines'] ) ), (string) wp_json_encode( $plans[0]['issues'] ) );
		}
	}

	/**
	 * Every definition of the vectors with what is chosen there, and one with every kind of node, rule and reference.
	 *
	 * @return iterable<string, array{stdClass, stdClass, CatalogSnapshot}>
	 */
	public static function originals(): iterable {
		foreach ( Vectors::data_sets() as $name => list( $vector ) ) {
			foreach ( $vector->inputs as $index => $input ) {
				$document = $vector->documents[ $input->definitionRevision ?? '' ] ?? null;

				if ( null !== $document && self::is_readable( $vector, $document, $input ) ) {
					yield "$name $index" => array( $document, $input, VectorCatalog::snapshot( $vector->catalog ) );
				}
			}
		}

		$workshop        = json_decode( Workbench::WORKSHOP );
		$workshop->rules = array( ...$workshop->rules, ...json_decode( self::RULES ) );

		$selection = json_decode( self::WORKSHOP );
		$catalog   = VectorCatalog::snapshot( Vectors::get( 'C01' )->catalog );
		yield 'attributes that no product has' => array( $workshop, $selection, $catalog );

		$valid = clone $selection;
		unset( $valid->bindingAttributes );
		yield 'every kind of node' => array( $workshop, $valid, $catalog );
	}

	/** Whatever an unfinished draft holds, a copy of it is another definition with the same content. */
	public function test_an_unfinished_draft_can_be_copied(): void {
		$copy = json_decode( DefinitionCopy::of( '{"id":"half","replaces":"wide","nodes":[{"id":5,"options":"none"},7,{"id":"a","price":1.5,"help":"ä/<"},{"id":"a"}],"rules":{"x":1},"translations":{"de_DE":[],"fr_FR":{"a.label":"A","odd":"B"}},"example":null,"targets":{}}' ) );

		$this->assertSame( array( 'wide', 5, 1.5, 'ä/<' ), array( $copy->replaces, $copy->nodes[0]->id, $copy->nodes[2]->price, $copy->nodes[2]->help ) );
		$this->assertSame( $copy->nodes[2]->id, $copy->nodes[3]->id );
		$this->assertStringStartsWith( 'n_', $copy->nodes[2]->id );
		$this->assertEquals(
			(object) array(
				"{$copy->nodes[2]->id}.label" => 'A',
				'odd'                         => 'B',
			),
			$copy->translations->fr_FR
		);
		$this->assertEquals( new stdClass(), $copy->targets );
	}

	private static function is_readable( Vector $vector, stdClass $document, stdClass $input ): bool {
		try {
			Selection::from_data( $input );
			Definition::from_data( $document );

			return array() !== $vector->catalog;
		} catch ( \Casoware\CustomChoices\Engine\InvalidInput ) {
			return false;
		}
	}

	/** Translations of all texts, and a preselected option, and one that amounts are relative to, wherever there can be one. */
	private static function with_texts( stdClass $document ): stdClass {
		$document = Vectors::copy( $document );
		$texts    = array();

		$walk = static function ( array $nodes ) use ( &$walk, &$texts ): void {
			foreach ( $nodes as $node ) {
				$texts[ "$node->id.label" ] = 'T' . count( $texts );

				foreach ( $node->options ?? array() as $option ) {
					$texts[ "$node->id.$option->id.label" ] = 'T' . count( $texts );
				}

				if ( isset( $node->options ) ) {
					$node->default  ??= 'checkboxes' === $node->type ? array( $node->options[0]->id ) : $node->options[0]->id;
					$node->relativeTo = $node->options[0]->id;
				}

				$walk( $node->children ?? array() );
			}
		};
		$walk( $document->nodes );

		foreach ( $document->rules as $rule ) {
			$texts[ "rules.$rule->id.reason" ] = 'T' . count( $texts );
		}

		$document->translations = (object) array( 'de_DE' => (object) $texts );

		return $document;
	}

	/**
	 * IDs of everything that has one, in the order of the document.
	 *
	 * @return list<string>
	 */
	private static function ids( stdClass $document ): array {
		$ids  = array( $document->id, ...array_column( $document->rules, 'id' ) );
		$walk = static function ( array $nodes ) use ( &$walk, &$ids ): void {
			foreach ( $nodes as $node ) {
				$ids[] = $node->id;
				array_push( $ids, ...array_column( $node->bindings ?? array(), 'role' ) );

				foreach ( $node->options ?? array() as $option ) {
					$ids[] = $option->id;
					array_push( $ids, ...array_column( $option->bindings ?? array(), 'role' ) );
				}

				$walk( $node->children ?? array() );
			}
		};
		$walk( $document->nodes );

		return $ids;
	}

	/**
	 * Lists keep their order; the keys of a map have none.
	 */
	private static function sorted( mixed $value ): mixed {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$value = array_map( self::sorted( ... ), $value );

		if ( ! array_is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}

		return $value;
	}
}
