<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Validation;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * What the schemas cannot say: a definition that cannot be used is not read, and one that is wrong is not published.
 */
final class PublicationTest extends TestCase {
	private const BINDING = '{"role":"r1","productId":5,"units":{"per":"host","count":1},"price":{"mode":"catalog"},"fulfillment":"virtual"}';

	/**
	 * @param string       $operations RFC 6902 operations.
	 * @param list<string> $expected   Code and path of every issue.
	 */
	#[DataProvider( 'unreadable' )]
	public function test_a_definition_without_a_meaning_is_not_read( string $key, string $operations, array $expected ): void {
		$document = self::patched( $key, $operations );

		$this->assertSame( $expected, self::issues_of( static fn() => Definition::from_data( $document ) ) );
	}

	/**
	 * @return array<string, array{string, string, list<string>}>
	 */
	public static function unreadable(): array {
		$rule   = static fn( string $when, string $then = '{"hide":{"field":"sleeve"}}' ): string => self::add( '/rules/-', "{\"id\":\"r\",\"when\":$when,\"then\":[$then]}" );
		$nested = static fn( int $levels ): string => str_repeat( '{"not":', $levels - 1 ) . '{"isSet":{"field":"length"}}' . str_repeat( '}', $levels - 1 );
		$swatch = static fn( string $color ): string => self::add( '/nodes/-', '{"id":"a","kind":"field","type":"swatch","options":[{"id":"o","label":"Copper","outcome":"none"' . $color . '}]}' );
		$nodes  = '[' . implode( ',', array_map( static fn( int $i ): string => "{\"id\":\"n$i\",\"kind\":\"display\",\"type\":\"separator\"}", range( 1, 253 ) ) ) . ']';

		return array(
			'malformed parts before unknown properties' => array( 'cable@7', self::add( '/a', '1' ) . self::add( '/nodes/0/x', '1' ) . self::add( '/revision', '0' ), array( 'malformed_input revision', 'unexpected_property nodes/0/x', 'unexpected_property a' ) ),
			'a field without a type'                    => array( 'cable@7', self::add( '/nodes/-', '{"id":"a","kind":"field"}' ), array( 'malformed_input nodes/4/type' ) ),
			'a type of another kind'                    => array( 'cable@7', self::add( '/nodes/-', '{"id":"a","kind":"field","type":"heading"}' ), array( 'malformed_input nodes/4/type' ) ),
			'a type on a kind without types'            => array( 'cable@7', self::add( '/nodes/3/type', '"text"' ), array( 'unexpected_property nodes/3/type' ) ),
			'a property of another kind'                => array( 'cable@7', self::add( '/nodes/0/bindings', '[]' ), array( 'unexpected_property nodes/0/bindings' ) ),
			'a constraint of another type'              => array( 'cable@7', self::add( '/nodes/2/constraints/min', '"1"' ), array( 'unexpected_property nodes/2/constraints/min' ) ),
			'a choice without options'                  => array( 'cable@7', self::add( '/nodes/-', '{"id":"a","kind":"field","type":"radio"}' ), array( 'malformed_input nodes/4/options' ) ),
			'a slot without a source'                   => array( 'cable@7', self::add( '/nodes/-', '{"id":"a","kind":"slot"}' ), array( 'malformed_input nodes/4/source', 'malformed_input nodes/4/price', 'malformed_input nodes/4/link', 'malformed_input nodes/4/fulfillment', 'malformed_input nodes/4/select', 'malformed_input nodes/4/units' ) ),
			'a fixed price without an amount'           => array( 'cable@7', self::add( '/nodes/1/bindings/0/price/mode', '"fixed"' ), array( 'malformed_input nodes/1/bindings/0/price/amount' ) ),
			'a percentage without basis points'         => array( 'cable@7', self::add( '/nodes/1/bindings/0/price/mode', '"percentOff"' ), array( 'malformed_input nodes/1/bindings/0/price/bps' ) ),
			'an amount that the price does not use'     => array( 'cable@7', self::add( '/nodes/3/price/amount', '5' ), array( 'unexpected_property nodes/3/price/amount' ) ),
			'an outcome without its bindings'           => array( 'cable@7', self::add( '/nodes/0/options/0/outcome', '"bindings"' ), array( 'malformed_input nodes/0/options/0/bindings' ) ),
			'bindings that the outcome denies'          => array( 'cable@7', self::add( '/nodes/0/options/1/outcome', '"none"' ), array( 'unexpected_property nodes/0/options/1/bindings' ) ),
			'a wrong child'                             => array( 'guided@3', self::add( '/nodes/1/children/0/type', '"radio"' ), array( 'malformed_input nodes/1/children/0/options', 'unexpected_property nodes/1/children/0/constraints/maxGraphemes', 'unexpected_property nodes/1/children/0/bindings' ) ),
			'a target that names nothing'               => array( 'cable@7', self::add( '/targets/exclude/-', '{}' ), array( 'malformed_input targets/exclude/0' ) ),
			'an empty condition'                        => array( 'cable@7', $rule( '{}' ), array( 'malformed_input rules/0/when' ) ),
			'an empty effect'                           => array( 'cable@7', $rule( '{"isSet":{"field":"length"}}', '{}' ), array( 'malformed_input rules/0/then/0' ) ),
			'a comparison with one side'                => array( 'cable@7', $rule( '{"eq":[{"field":"length"}]}' ), array( 'malformed_input rules/0/when/eq' ) ),
			'a comparison of two literals'              => array( 'cable@7', $rule( '{"all":[{"eq":["long","long"]}]}' ), array( 'malformed_input rules/0/when/all/0/eq/0' ) ),
			'an operand with two sources'               => array( 'cable@7', $rule( '{"isSet":{"field":"length","slot":"offer"}}' ), array( 'malformed_input rules/0/when/isSet' ) ),
			'a fraction as a literal'                   => array( 'cable@7', $rule( '{"gt":[{"host":"quantity"},1.5]}' ), array( 'malformed_input rules/0/when/gt/1' ) ),
			'null as a literal'                         => array( 'cable@7', $rule( '{"eq":[{"field":"label"},null]}' ), array( 'malformed_input rules/0/when/eq/1' ) ),
			'a day that does not exist'                 => array( 'cable@7', $rule( '{"between":{"from":"2026-02-30","to":"2026-03-01"}}' ), array( 'malformed_input rules/0/when/between/from' ) ),
			'a target with field and slot'              => array( 'cable@7', $rule( '{"isSet":{"field":"length"}}', '{"hide":{"field":"sleeve","slot":"offer"}}' ), array( 'malformed_input rules/0/then/0/hide' ) ),
			'33 levels of conditions'                   => array( 'cable@7', $rule( $nested( 33 ) ), array( 'limit_exceeded rules/0/when' . str_repeat( '/not', 32 ) ) ),
			'257 nodes with a child'                    => array( 'guided@3', self::add( '/nodes', $nodes ) . self::add( '/nodes/-', (string) json_encode( Vectors::read( 'definitions.json' )->definitions->{'guided@3'}->nodes[1] ) ) . self::add( '/nodes/-', '{"id":"x1","kind":"display","type":"separator"}' ) . self::add( '/nodes/-', '{"id":"x2","kind":"display","type":"separator"}' ), array( 'limit_exceeded nodes' ) ),
			'257 nodes'                                 => array( 'guided@3', self::add( '/nodes', $nodes ) . implode( '', array_fill( 0, 4, self::add( '/nodes/-', '{"id":"x","kind":"display","type":"separator"}' ) ) ), array( 'limit_exceeded nodes' ) ),
			'a color outside a swatch'                  => array( 'cable@7', self::add( '/nodes/0/options/1/color', '"#c08040"' ), array( 'unexpected_property nodes/0/options/1/color' ) ),
			'a text with amounts relative to something' => array( 'cable@7', self::add( '/nodes/2/relativeTo', '"standard"' ), array( 'unexpected_property nodes/2/relativeTo' ) ),
			'a color of a node'                         => array( 'cable@7', self::add( '/nodes/0/color', '"#c08040"' ), array( 'unexpected_property nodes/0/color' ) ),
			'a color by name'                           => array( 'cable@7', $swatch( ',"color":"red"' ), array( 'malformed_input nodes/4/options/0/color' ) ),
			'a color in capitals'                       => array( 'cable@7', $swatch( ',"color":"#C08040"' ), array( 'malformed_input nodes/4/options/0/color' ) ),
			'an image without a picture'                => array( 'cable@7', self::add( '/nodes/-', '{"id":"a","kind":"display","type":"image","label":"A cable"}' ), array( 'malformed_input nodes/4/imageId' ) ),
			'a picture of a heading'                    => array( 'cable@7', self::add( '/nodes/-', '{"id":"a","kind":"display","type":"heading","imageId":7}' ), array( 'unexpected_property nodes/4/imageId' ) ),
			'a picture of a field'                      => array( 'cable@7', self::add( '/nodes/0/imageId', '7' ), array( 'unexpected_property nodes/0/imageId' ) ),
			'a picture of a slot'                       => array( 'cable@7', self::add( '/nodes/3/imageId', '7' ), array( 'unexpected_property nodes/3/imageId' ) ),
			'a fraction in the example'                 => array( 'cable@7', self::add( '/example', '{"quantity":1.5}' ), array( 'malformed_input example/quantity' ) ),
		);
	}

	public function test_the_limits_themselves_are_allowed(): void {
		$when = str_repeat( '{"all":[', 31 ) . '{"isSet":{"field":"length"}}' . str_repeat( ']}', 31 );
		$text = (string) json_encode( self::patched( 'cable@7', self::add( '/rules/-', "{\"id\":\"r\",\"when\":$when,\"then\":[{\"hide\":{\"field\":\"sleeve\"}}]}" ) ) );

		$this->assertSame( array(), ( new Publication() )->check( Definition::from_json( $text ) ) );
	}

	/**
	 * @param string       $operations RFC 6902 operations.
	 * @param list<string> $expected   Code and path of every issue.
	 */
	#[DataProvider( 'unpublishable' )]
	public function test_a_wrong_definition_is_not_published( string $key, string $operations, array $expected ): void {
		$definition = Definition::from_data( self::patched( $key, $operations ) );

		$this->assertSame( $expected, self::texts( ( new Publication() )->check( $definition ) ) );
	}

	/**
	 * @return array<string, array{string, string, list<string>}>
	 */
	public static function unpublishable(): array {
		$rule    = static fn( string $when, string $then, string $id = 'r' ): string => self::add( '/rules/-', "{\"id\":\"$id\",\"when\":$when,\"then\":[$then]}" );
		$field   = static fn( string $type, string $more ): string => self::add( '/nodes/-', "{\"id\":\"new\",\"kind\":\"field\",\"type\":\"$type\",$more}" );
		$alpha   = '{"eq":[{"field":"source"},"alpha"]}';
		$choice  = '"options":[{"id":"a","label":"A","outcome":"bindings","bindings":[' . self::BINDING . ']},{"id":"b","label":"B","outcome":"bindings","bindings":[' . self::BINDING . ']},{"id":"c","label":"C","outcome":"none","visible":false}]';
		$several = '"options":[{"id":"a","label":"A","outcome":"none"},{"id":"b","label":"B","outcome":"bindings","bindings":[' . self::BINDING . ']}]';
		$per     = static fn( string $path, string $value ): string => str_replace( $path, $value, self::BINDING );

		return array(
			// IDs.
			'two nodes with one ID'                    => array( 'guided@3', self::add( '/nodes/2/id', '"engraving"' ), array( 'id_collision nodes/2/id' ) ),
			'two options with one ID'                  => array( 'cable@7', self::add( '/nodes/0/options/1/id', '"standard"' ), array( 'id_collision nodes/0/options/1/id' ) ),
			'two rules with one ID'                    => array( 'guided@3', self::add( '/rules/1/id', '"lead-alpha"' ), array( 'id_collision rules/1/id' ) ),
			'a role in two fields'                     => array( 'cable@7', self::add( '/nodes/1/bindings/0/role', '"length"' ), array( 'id_collision nodes/1/bindings/0/role' ) ),
			'a role with the path of a slot'           => array( 'cable@7', self::add( '/nodes/1/bindings/0/role', '"offer"' ), array( 'id_collision nodes/1/bindings/0/role' ) ),
			'a role with the path of the host'         => array( 'cable@7', self::add( '/nodes/1/bindings/0/role', '"host"' ), array( 'id_collision nodes/1/bindings/0/role' ) ),
			'a role twice in one option'               => array( 'lamp@1', self::add( '/nodes/0/options/4/bindings/1/role', '"clip"' ), array( 'id_collision nodes/0/options/4/bindings/1/role' ) ),
			'a role in two options of a single choice' => array( 'cable@7', $field( 'radio', $choice ), array() ),
			'a role in two options of a multi choice'  => array( 'cable@7', $field( 'checkboxes', $choice ), array( 'id_collision nodes/4/options/1/bindings/0/role' ) ),

			// References.
			'a rule reads no node'                     => array( 'cable@7', $rule( '{"isSet":{"field":"gone"}}', '{"hide":{"field":"sleeve"}}' ), array( 'invalid_reference rules/0/when' ) ),
			'a rule reads a slot as a field'           => array( 'cable@7', $rule( '{"isSet":{"field":"offer"}}', '{"hide":{"field":"sleeve"}}' ), array( 'invalid_reference rules/0/when' ) ),
			'a rule reads an option that is gone'      => array( 'cable@7', $rule( '{"in":[{"field":"length"},["long","gone"]]}', '{"hide":{"field":"sleeve"}}' ), array( 'invalid_reference rules/0/when' ) ),
			'a rule compares other types'              => array( 'cable@7', $rule( '{"eq":[{"field":"sleeve"},"yes"]}', '{"hide":{"field":"label"}}' ), array( 'malformed_input rules/0/when' ) ),
			'a rule orders texts'                      => array( 'cable@7', $rule( '{"gt":[{"attribute":"pa_finish"},"a"]}', '{"hide":{"field":"label"}}' ), array( 'malformed_input rules/0/when' ) ),
			'a rule changes no node'                   => array( 'cable@7', $rule( '{"isSet":{"field":"length"}}', '{"require":{"slot":"gone"}}' ), array( 'invalid_reference rules/0/then' ) ),
			'a rule changes an option that is gone'    => array( 'lamp@1', $rule( '{"isSet":{"field":"shade"}}', '{"disable":{"field":"mounting","option":"gone"}}' ), array( 'invalid_reference rules/0/then' ) ),
			'a rule allows a product of no source'     => array( 'guided@3', self::add( '/rules/0/then/0/allowOnly/products', '[201,999]' ), array( 'invalid_reference rules/0/then' ) ),
			'an answer as units of a text'             => array( 'cable@7', $field( 'text', '"bindings":[' . $per( '"per":"host"', '"per":"answer"' ) . ']' ), array( 'invalid_reference nodes/4/bindings/0/units/per' ) ),
			'an answer as units of a number'           => array( 'cable@7', $field( 'number', '"bindings":[' . $per( '"per":"host"', '"per":"answer"' ) . ']' ), array() ),
			'an answer as price of a number'           => array( 'cable@7', $field( 'number', '"bindings":[' . $per( '"catalog"', '"answer"' ) . ']' ), array( 'invalid_reference nodes/4/bindings/0/price/mode' ) ),
			'an answer as price of an amount'          => array( 'cable@7', $field( 'amount', '"bindings":[' . $per( '"catalog"', '"answer"' ) . ']' ), array() ),
			'a definition that replaces itself'        => array( 'cable@7', self::add( '/replaces', '"cable"' ), array( 'invalid_reference replaces' ) ),
			'an example that is no selection'          => array( 'cable@7', self::add( '/example', '{"hostId":100,"quantity":1,"definitionRevision":"cable@7","answers":{},"choices":[],"price":1}' ), array( 'unexpected_property example/price' ) ),

			// The option that amounts are relative to.
			'amounts relative to an option'            => array( 'cable@7', self::add( '/nodes/0/relativeTo', '"long"' ), array() ),
			'relative to an option that is gone'       => array( 'cable@7', self::add( '/nodes/0/relativeTo', '"gone"' ), array( 'unknown_option nodes/0/relativeTo' ) ),
			'relative to a hidden option'              => array( 'lamp@1', self::add( '/nodes/0/relativeTo', '"legacy"' ), array( 'hidden_option nodes/0/relativeTo' ) ),
			'relative, with several answers'           => array( 'cable@7', $field( 'checkboxes', '"relativeTo":"a",' . $several ), array( 'unexpected_property nodes/4/relativeTo' ) ),
			'relative, with several images'            => array( 'cable@7', $field( 'images', '"relativeTo":"a","constraints":{"maxSelected":2},' . $several ), array( 'unexpected_property nodes/4/relativeTo' ) ),
			'relative, with one image'                 => array( 'cable@7', $field( 'images', '"relativeTo":"a","constraints":{"maxSelected":1},' . $several ), array() ),
			'relative, with items'                     => array( 'cable@7', $field( 'radio', '"relativeTo":"a","shownAs":"item",' . $choice ), array( 'unexpected_property nodes/4/relativeTo' ) ),
			'relative, with a price once'              => array( 'cable@7', $field( 'radio', '"relativeTo":"a",' . str_replace( '"per":"host"', '"per":"group"', $choice ) ), array( 'unexpected_property nodes/4/relativeTo' ) ),

			// Defaults.
			'a default without its option'             => array( 'cable@7', self::add( '/nodes/0/default', '"gone"' ), array( 'invalid_default nodes/0/default' ) ),
			'a default that is hidden'                 => array( 'lamp@1', self::add( '/nodes/0/default', '"legacy"' ), array( 'invalid_default nodes/0/default' ) ),
			'a default that is there'                  => array( 'lamp@1', self::add( '/nodes/0/default', '"none"' ), array() ),
			'no default'                               => array( 'lamp@1', self::add( '/nodes/0/default', 'null' ), array() ),
			'an empty default of a choice'             => array( 'lamp@1', self::add( '/nodes/0/default', '""' ), array( 'invalid_default nodes/0/default' ) ),
			'two defaults of a single choice'          => array( 'lamp@1', self::add( '/nodes/0/default', '["none"]' ), array( 'invalid_default nodes/0/default' ) ),
			'a text as default of a toggle'            => array( 'cable@7', self::add( '/nodes/1/default', '"1"' ), array( 'invalid_default nodes/1/default' ) ),
			'false as default of a toggle'             => array( 'cable@7', self::add( '/nodes/1/default', 'false' ), array() ),
			'a default of 12 characters'               => array( 'cable@7', self::add( '/nodes/2/default', (string) json_encode( str_repeat( "e\u{301}", 12 ) ) ), array() ),
			'a default of 13 characters'               => array( 'cable@7', self::add( '/nodes/2/default', '"abcdefghijklm"' ), array( 'invalid_default nodes/2/default' ) ),
			'a default off the step'                   => array( 'cable@7', $field( 'number', '"default":"1.7","constraints":{"min":"0.5","max":"3","step":"0.5","scale":1}' ), array( 'invalid_default nodes/4/default' ) ),
			'a default on the step'                    => array( 'cable@7', $field( 'number', '"default":"2","constraints":{"min":"0.5","max":"3","step":"0.5","scale":1}' ), array() ),
			'default units outside the range'          => array( 'cable@7', self::add( '/nodes/3/units/default', '3' ), array( 'invalid_default nodes/3/units/default' ) ),

			// Cycles.
			'a rule that depends on itself'            => array( 'guided@3', $rule( $alpha, '{"disable":{"field":"source","option":"beta"}}' ), array( 'cycle rules/2' ) ),
			'two rules that wait for each other'       => array( 'cable@7', $rule( '{"isSet":{"field":"sleeve"}}', '{"hide":{"field":"label"}}', 'a' ) . $rule( '{"isSet":{"field":"length"}}', '{"hide":{"field":"sleeve"}}', 'b' ) . $rule( '{"not":{"isSet":{"field":"label"}}}', '{"hide":{"field":"sleeve"}}', 'c' ), array( 'cycle rules/0', 'cycle rules/2' ) ),
			'a rule hides the parent of what it reads' => array( 'guided@3', $rule( '{"isSet":{"field":"engraving"}}', '{"hide":{"slot":"lead"}}' ), array( 'cycle rules/2' ) ),

			// Dead ends.
			'a required choice with nothing visible'   => array( 'cable@7', self::add( '/nodes/0/options/0/visible', 'false' ) . self::add( '/nodes/0/options/1/visible', 'false' ), array( 'unreachable nodes/0/options' ) ),
			'limits that exclude each other'           => array( 'cable@7', self::add( '/nodes/2/constraints/minGraphemes', '13' ), array( 'unreachable nodes/2/constraints/maxGraphemes' ) ),
			'more answers than options'                => array( 'cable@7', $field( 'images', '"constraints":{"minSelected":2},"options":[{"id":"a","label":"A","outcome":"none"}]' ), array( 'unreachable nodes/4/constraints/minSelected' ) ),
			'an option that forbids a required slot'   => array( 'guided@3', $rule( $alpha, '{"exclude":{"slot":"lead","products":[201,202]}}' ), array( 'unreachable nodes/0/options/0' ) ),
			'an option that needs what it disables'    => array( 'guided@3', $rule( $alpha, '{"require":{"slot":"offer"},"disable":{"slot":"offer"}}' ), array( 'unreachable nodes/0/options/0' ) ),
			'an option that hides what it needs'       => array( 'guided@3', $rule( $alpha, '{"require":{"slot":"offer"},"hide":{"slot":"offer"}}' ), array() ),
			'a product that forbids what it needs'     => array( 'guided@3', $rule( '{"eq":[{"slot":"lead"},203]}', '{"require":{"slot":"offer"},"exclude":{"slot":"offer","products":[300]}}' ), array( 'unreachable nodes/1/source/products/2' ) ),
			'days in the wrong order'                  => array( 'cable@7', $rule( '{"between":{"from":"2026-02-02","to":"2026-02-01"}}', '{"hide":{"field":"sleeve"}}' ), array( 'unreachable rules/0/when' ) ),
		);
	}

	public function test_definitions_of_one_host_may_not_share_ids(): void {
		$definitions = Vectors::get( 'V01' )->definitions();

		$this->assertSame( array(), Publication::collisions( $definitions['cable@7'], $definitions['lamp@1'] ) );
		$this->assertSame(
			array( 'id_collision mat/nodes/0/id', 'id_collision mat/nodes/0/options/0/bindings/0/role' ),
			self::texts( Publication::collisions( $definitions['lamp@1'], $definitions['mat@1'] ) )
		);
	}

	/**
	 * @param list<string> $expected
	 */
	#[DataProvider( 'selections' )]
	public function test_the_limits_of_a_selection( string $json, array $expected ): void {
		$this->assertSame( $expected, self::issues_of( static fn(): array => Selection::from_json( $json )->structure_issues() ) );
	}

	/**
	 * @return array<string, array{string, list<string>}>
	 */
	public static function selections(): array {
		$with   = static fn( string $answers, string ...$choices ): string => '{"hostId":1,"quantity":1,"definitionRevision":"a@1","answers":' . $answers . ',"choices":[' . implode( ',', $choices ) . ']}';
		$choice = static fn( string $path ): string => '{"path":"' . $path . '","productId":1,"units":1}';
		$fill   = 65536 - strlen( $with( '{"a":""}' ) );

		return array(
			'the largest text'        => array( $with( '{"a":"' . str_repeat( 'x', $fill ) . '"}' ), array() ),
			'one byte more'           => array( $with( '{"a":"' . str_repeat( 'x', $fill + 1 ) . '"}' ), array( 'limit_exceeded ' ) ),
			'too deep'                => array( str_repeat( '[', 17 ) . str_repeat( ']', 17 ), array( 'limit_exceeded ' ) ),
			'not JSON'                => array( '{', array( 'malformed_input ' ) ),
			'half a character'        => array( $with( '{"a":"\ud800"}' ), array( 'malformed_input ' ) ),
			'a list instead of a map' => array( $with( '[]' ), array( 'malformed_input answers' ) ),
			'null as an answer'       => array( $with( '{"a":null}' ), array( 'malformed_input answers/a' ) ),
			'a path twice'            => array( $with( '{}', $choice( 'a' ), $choice( 'b' ), $choice( 'a' ) ), array( 'duplicate_path choices/2/path' ) ),
			'99 choices and the host' => array( $with( '{}', ...array_map( static fn( int $i ): string => $choice( "a/$i" ), range( 1, 99 ) ) ), array() ),
			'100 choices'             => array( $with( '{}', ...array_map( static fn( int $i ): string => $choice( "a/$i" ), range( 1, 100 ) ) ), array( 'limit_exceeded choices' ) ),
		);
	}

	private static function add( string $path, string $value ): string {
		return "{\"op\":\"add\",\"path\":\"$path\",\"value\":$value},";
	}

	private static function patched( string $key, string $operations ): stdClass {
		return Vectors::patch( Vectors::read( 'definitions.json' )->definitions->{$key}, json_decode( '[' . rtrim( $operations, ',' ) . ']', false, 512, JSON_THROW_ON_ERROR ) );
	}

	/**
	 * @param callable(): mixed $action Returns issues or throws them.
	 * @return list<string>
	 */
	private static function issues_of( callable $action ): array {
		try {
			$issues = $action();
		} catch ( InvalidInput $error ) {
			return self::texts( $error->issues );
		}

		return is_array( $issues ) ? self::texts( $issues ) : array();
	}

	/**
	 * @param list<Issue> $issues
	 * @return list<string>
	 */
	private static function texts( array $issues ): array {
		return array_map( static fn( Issue $issue ): string => "{$issue->error->value} {$issue->path}", $issues );
	}
}
