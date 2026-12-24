<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Validation;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\Operand;
use Casoware\CustomChoices\Engine\Definition\Operator;
use Casoware\CustomChoices\Engine\Definition\Unknown;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\DefinitionShapes;
use Casoware\CustomChoices\Engine\Validation\Issues;
use Casoware\CustomChoices\Engine\Validation\NodeKind;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Engine\Validation\Shape;
use Casoware\CustomChoices\Tests\Support\Vectors;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ReadingTest extends TestCase {
	public function test_missing_empty_false_zero_and_none_stay_different(): void {
		$selection = Selection::from_json( '{"hostId":1,"quantity":1,"definitionRevision":"a@1+b@2","answers":{"text":"","off":false,"zero":"0","none":"none","list":[]},"choices":[{"path":"a","productId":2,"units":1},{"path":"b","productId":2,"units":1,"independent":false}]}' );

		$this->assertSame(
			array(
				'text' => '',
				'off'  => false,
				'zero' => '0',
				'none' => 'none',
				'list' => array(),
			),
			$selection->answers
		);
		$this->assertNull( $selection->choices[0]->independent );
		$this->assertFalse( $selection->choices[1]->independent );
		$this->assertSame( array( 'a@1', 'b@2' ), $selection->revision_keys() );
	}

	public function test_canonical_json_ignores_the_order_of_keys_and_keeps_everything_else(): void {
		$this->assertSame( '{"":[],"10":{},"9":[2,1],"a":"é/\"","b":null}', Json::canonical( Json::decode( '{ "b": null, "a": "\u00e9\/\"", "9": [2.0, 1], "10": {}, "": [] }', null, 8 ) ) );

		$this->expectException( \InvalidArgumentException::class );
		Json::canonical( array( 1.5 ) );
	}

	/**
	 * @param array<string, string|int|bool|list<string>|Unknown> $values By operand name; a missing one has no value.
	 */
	#[DataProvider( 'conditions' )]
	public function test_a_missing_value_satisfies_only_is_unset( string $when, array $values, ?bool $expected ): void {
		$document = Vectors::patch( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}, json_decode( '[{"op":"add","path":"/rules/-","value":{"id":"r","when":' . $when . ',"then":[{"hide":{"field":"sleeve"}}]}}]' ) );
		$value    = static fn( Operand $operand ): string|int|bool|array|Unknown|null => $values[ $operand->name ] ?? null;

		$this->assertSame( $expected, Definition::from_data( $document )->rules[0]->when->evaluate( $value, new DateTimeImmutable( '2026-02-28 23:59:59' ) ) );
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, bool|null}>
	 */
	public static function conditions(): array {
		$equal = '{"eq":[{"field":"a"},"x"]}';

		return array(
			'missing equals nothing'          => array( $equal, array(), null ),
			'missing is not different either' => array( '{"ne":[{"field":"a"},"x"]}', array(), null ),
			'nor when negated'                => array( "{\"not\":$equal}", array(), null ),
			'missing is unset'                => array( '{"isUnset":{"field":"a"}}', array(), true ),
			'false is set'                    => array( '{"isSet":{"field":"a"}}', array( 'a' => false ), true ),
			'zero is set'                     => array( '{"isSet":{"field":"a"}}', array( 'a' => '0' ), true ),
			'unknown is neither'              => array( '{"isUnset":{"field":"a"}}', array( 'a' => Unknown::Value ), null ),
			'false is not zero'               => array( '{"eq":[{"field":"a"},0]}', array( 'a' => false ), false ),
			'a different value'               => array( "{\"not\":$equal}", array( 'a' => 'y' ), true ),
			'one true part is enough for any' => array( "{\"any\":[{\"eq\":[{\"field\":\"b\"},1]},$equal]}", array( 'a' => 'x' ), true ),
			'one false part settles all'      => array( "{\"all\":[{\"eq\":[{\"field\":\"b\"},1]},$equal]}", array( 'a' => 'y' ), false ),
			'several operators mean all'      => array( '{"gt":[{"field":"a"},"9"],"lte":[{"field":"a"},"10.5"]}', array( 'a' => '10.5' ), true ),
			'numbers are not ordered as text' => array( '{"lt":[{"field":"a"},9]}', array( 'a' => '10' ), false ),
			'in'                              => array( '{"in":[{"slot":"a"},[1,2]]}', array( 'a' => 2 ), true ),
			'contains'                        => array( '{"contains":[{"field":"a"},"y"]}', array( 'a' => array( 'x', 'y' ) ), true ),
			'the last day belongs to it'      => array( '{"between":{"from":"2026-02-01","to":"2026-02-28"}}', array(), true ),
			'the day after does not'          => array( '{"between":{"from":"2026-02-01","to":"2026-02-27"}}', array(), false ),
		);
	}

	public function test_a_new_node_kind_is_added_without_touching_the_others(): void {
		$kinds = NodeKinds::built_in()->with( $this->rating_kind() );
		$json  = static fn( string $node ): string => '{"schemaVersion":1,"id":"d","revision":1,"preset":"fields","targets":{"include":[],"exclude":[]},"nodes":[' . $node . '],"rules":[]}';
		$valid = $json( '{"id":"a","kind":"rating","stars":5}' );

		$definition = Definition::from_json( $valid, $kinds );
		$this->assertSame( 5, $definition->nodes[0]->stars ?? null );
		$this->assertSame( array(), ( new Publication( $kinds ) )->check( $definition ) );
		$this->assertSame( 'unreachable', ( new Publication( $kinds ) )->check( Definition::from_json( $json( '{"id":"a","kind":"rating","stars":0}' ), $kinds ) )[0]->error->value );

		foreach ( array(
			array( $valid, NodeKinds::built_in(), 'nodes/0/kind' ),
			array( $json( '{"id":"a","kind":"rating"}' ), $kinds, 'nodes/0/stars' ),
		) as [ $document, $known, $path ] ) {
			try {
				Definition::from_json( $document, $known );
				$this->fail( 'The definition was read' );
			} catch ( InvalidInput $error ) {
				$this->assertSame( $path, $error->issues[0]->path );
			}
		}
	}

	private function rating_kind(): NodeKind {
		return new class() implements NodeKind {
			public function kind(): string {
				return 'rating';
			}

			public function types(): array {
				return array();
			}

			public function properties( DefinitionShapes $shapes ): array {
				return $shapes->common() + array( 'stars' => $shapes->count() );
			}

			public function shape( DefinitionShapes $shapes ): Shape {
				return $shapes->node_of( $this, array( 'stars' ) );
			}

			public function read( stdClass $data, DefinitionReader $reader ): Node {
				return new readonly class( $data->id, $data->stars ) extends Node {
					public function __construct( string $id, public int $stars ) {
						parent::__construct( $id, 'rating', null, '', '', false, true );
					}

					public function rule_word(): string {
						return 'field';
					}

					public function refuse_comparison( Operator $operator, string|int|bool|array|null $literal ): ?IssueCode {
						return is_int( $literal ) ? null : IssueCode::MalformedInput;
					}
				};
			}

			public function check( Node $node, string $path, Issues $issues ): void {
				if ( 0 === ( $node->stars ?? null ) ) {
					$issues->add( IssueCode::Unreachable, "$path/stars" );
				}
			}
		};
	}
}
