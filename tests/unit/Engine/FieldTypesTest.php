<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\PriceContext;
use Casoware\CustomChoices\Engine\Validation\AnswerCheck;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What each type of field takes, what it refuses, and what rules do to it. Every case is a selection as a client could
 * send it, evaluated with one field named q.
 */
final class FieldTypesTest extends TestCase {
	private const MALFORMED = array( 'malformed_input answers/q' );

	private const SERVICE = '"bindings": [{"role": "service", "productId": 602, "units": {"per": "group", "count": 1}, "price": {"mode": "%s"}, "fulfillment": "virtual"}]';
	private const UNITS   = '"bindings": [{"role": "service", "productId": 602, "units": {"per": "answer", "count": 2}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}]';

	/** Red buys something, blue is hidden by the merchant. */
	private const OPTIONS = '"options": [
		{"id": "red", "label": "Red", "outcome": "bindings", "bindings": [{"role": "red", "productId": 603, "units": {"per": "group", "count": 1}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}]},
		{"id": "green", "label": "Green", "outcome": "base"}, {"id": "white", "label": "White", "outcome": "none"}, {"id": "blue", "label": "Blue", "outcome": "none", "visible": false}]';

	/**
	 * @param string       $field    Properties of the field.
	 * @param string|null  $given    JSON of the answer; null for none.
	 * @param mixed        $expected What is recorded, or a list with the code and path of every issue.
	 * @param array<string, int> $lines Amounts of what the answer buys.
	 */
	#[DataProvider( 'texts' )]
	#[DataProvider( 'numbers' )]
	#[DataProvider( 'choices' )]
	#[DataProvider( 'forgeries' )]
	public function test_an_answer( string $field, ?string $given, mixed $expected, array $lines = array() ): void {
		$plan = $this->answered( $field, $given );

		if ( is_array( $expected ) && str_contains( $expected[0], ' ' ) ) {
			$this->assertSame( $expected, $this->issues( $plan ) );
			return;
		}

		$this->assertInstanceOf( Plan::class, $plan, (string) json_encode( $plan ) );
		$this->assertSame( array(), Workbench::codes( $plan ) );
		$this->assertSame( $expected, $plan->answers[0]->value );
		$this->assertSame( null === $expected, 'omitted' === $plan->answers[0]->outcome );
		$this->assertSame( $lines, array_diff_key( Workbench::amounts( $plan ), array( 'host' => 0 ) ) );
		$this->assertSame( null === $expected ? array() : array( 'q' => $expected ), $plan->selection->answers, 'The selection keeps what was understood' );
	}

	/**
	 * @return array<string, array{string, string|null, mixed, 3?: array<string, int>}>
	 */
	public static function texts(): array {
		$text  = static fn( string $type, string $limits = '', string $more = '' ): string => "\"type\": \"$type\", $more \"constraints\": {" . $limits . '}, ' . sprintf( self::SERVICE, 'catalog' );
		$quote = static fn( string $value ): string => (string) json_encode( $value );
		$paid  = array( 'service' => 500 );
		$bad   = array( 'invalid_format q' );
		$cases = array(
			'a text'                            => array( $text( 'text' ), '"Café 7"', 'Café 7', $paid ),
			'no text'                           => array( $text( 'text' ), null, null ),
			'an empty text buys nothing'        => array( $text( 'text' ), '""', null ),
			'space of every kind around it'     => array( $text( 'text' ), $quote( " \t\u{A0}\u{3000}\u{200B}\u{FEFF}a  b\u{2009}\u{2028}\n" ), 'a  b', $paid ),
			'nothing but space'                 => array( $text( 'text' ), $quote( " \u{A0}\n\u{200B} " ), null ),
			'nothing that can be seen'          => array( $text( 'text' ), $quote( "\u{200E}\u{200D} \u{2060}" ), null ),
			'a required text of space'          => array( $text( 'text', more: '"required": true,' ), $quote( " \u{200B}" ), array( 'required q' ) ),
			'a line break in one line'          => array( $text( 'text' ), '"a\nb"', $bad ),
			'another line break in one line'    => array( $text( 'text' ), $quote( "a\u{2028}b" ), $bad ),
			'a tab in a text'                   => array( $text( 'text' ), '"a\tb"', $bad ),
			'a control character'               => array( $text( 'textarea' ), '"a\u0007b"', $bad ),
			'only a control character'          => array( $text( 'text' ), '"\u0000"', $bad ),
			'a control character of ISO 8859'   => array( $text( 'text' ), $quote( "a\u{9B}b" ), $bad ),
			'line breaks of every system'       => array( $text( 'textarea' ), $quote( "\r\none\r\ntwo\rthree\n\nfour\u{85}five\u{2029}six\r" ), "one\ntwo\nthree\n\nfour\nfive\nsix", $paid ),
			'a tab in a long text'              => array( $text( 'textarea' ), '"a\tb"', $bad ),
			'line breaks count'                 => array( $text( 'textarea', '"maxGraphemes": 2' ), '"a\r\nb"', array( 'too_long q' ) ),
			'letters with accents count once'   => array( $text( 'text', '"minGraphemes": 3, "maxGraphemes": 3' ), $quote( "e\u{301}\u{302}\u{E9}o" ), "e\u{301}\u{302}\u{E9}o", $paid ),
			'a family counts once'              => array( $text( 'text', '"maxGraphemes": 1' ), $quote( "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}" ), "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}", $paid ),
			'one character too few'             => array( $text( 'text', '"minGraphemes": 3' ), $quote( " e\u{301}a " ), array( 'too_short q' ) ),
			'one character too many'            => array( $text( 'text', '"maxGraphemes": 2' ), '"abc"', array( 'too_long q' ) ),
			'space around it is not counted'    => array( $text( 'text', '"maxGraphemes": 2' ), '"  ab  "', 'ab', $paid ),
			'an empty text is not too short'    => array( $text( 'text', '"minGraphemes": 3' ), '""', null ),

			'letters of any script'             => array( $text( 'text', '"charset": "letters"' ), $quote( "Ze\u{308}\u{5D0}\u{4E2D}\u{645}\u{200C}\u{645}" ), "Ze\u{308}\u{5D0}\u{4E2D}\u{645}\u{200C}\u{645}", $paid ),
			'a digit among letters'             => array( $text( 'text', '"charset": "letters"' ), '"ab1"', $bad ),
			'a space among letters'             => array( $text( 'text', '"charset": "letters"' ), '"a b"', $bad ),
			'an accent alone is no letter'      => array( $text( 'text', '"charset": "letters"' ), $quote( "\u{301}" ), $bad ),
			'digits keep their zeros'           => array( $text( 'text', '"charset": "digits"' ), '"0070"', '0070', $paid ),
			'a letter among digits'             => array( $text( 'text', '"charset": "digits"' ), '"7a"', $bad ),
			'a sign among digits'               => array( $text( 'text', '"charset": "digits"' ), '"-7"', $bad ),
			'letters and digits'                => array( $text( 'text', '"charset": "alphanumeric"' ), '"Ab9ß"', 'Ab9ß', $paid ),
			'a hyphen among letters and digits' => array( $text( 'text', '"charset": "alphanumeric"' ), '"A-9"', $bad ),
			'a digit drawn as an emoji'         => array( $text( 'text', '"charset": "alphanumeric"' ), $quote( "1\u{FE0F}\u{20E3}" ), $bad ),
			'any character'                     => array( $text( 'text', '"charset": "any"' ), '"<b>&amp; \"%s\" \\\\"', '<b>&amp; "%s" \\', $paid ),
			'the longest answer in time'        => array( $text( 'text', '"charset": "letters"' ), '"' . str_repeat( 'a', 60000 ) . '1"', $bad ),

			'an email address'                  => array( $text( 'email' ), '" Jo.O\'Neil+shop@mail.example.com "', 'Jo.O\'Neil+shop@mail.example.com', $paid ),
			'no email address'                  => array( $text( 'email' ), '""', null ),
			'an email address that is too long' => array( $text( 'email', '"maxGraphemes": 10' ), '"alex@shop.test"', array( 'too_long q' ) ),
			'a web address'                     => array( $text( 'url' ), '"https://example.com/a?b=c&d=%20#e"', 'https://example.com/a?b=c&d=%20#e', $paid ),
			'no web address'                    => array( $text( 'url' ), '" "', null ),
		);

		foreach ( array( 'alex', 'alex@', '@shop.test', 'alex@shop', 'alex@@shop.test', 'a b@shop.test', 'alex@shop.test, eve@shop.test', 'Alex <alex@shop.test>', '"<b>"@shop.test', 'alex@[192.0.2.1]', "alex@shop.test\nBcc: eve@shop.test" ) as $wrong ) {
			$cases[ "no email address: $wrong" ] = array( $text( 'email' ), $quote( $wrong ), $bad );
		}

		foreach ( array( 'HTTP://EXAMPLE.COM', 'http://localhost:8080', 'https://xn--bcher-kva.example./', 'https://bücher.example/größe', 'https://192.0.2.1?x', 'https://[2001:db8::1]:443/', 'https://my_shop.example:65535#top', 'https://example.com/<script>' ) as $address ) {
			$cases[ "a web address: $address" ] = array( $text( 'url' ), $quote( $address ), $address, $paid );
		}

		foreach ( array( 'example.com', '//example.com', '/path', 'https:/example.com', 'https://', 'https:///path', 'https://?x', 'ftp://example.com', 'javascript:alert(1)//https://example.com', 'data:text/html,x', 'https://user@example.com', 'https://example.com:secret@evil.example', 'https://exam ple.com', 'https://example.com/a b', 'https://.example.com', 'https://a..example', 'https://-a.example', 'https://a-.example', 'https://example.com:', 'https://example.com:65536', 'https://example.com:80a', 'https://999.1.1.1', 'https://1.2.3', 'https://[::g]', 'https://[192.0.2.1]', 'https://example.com\\@evil.example', 'https://%65xample.com' ) as $wrong ) {
			$cases[ "no web address: $wrong" ] = array( $text( 'url' ), $quote( $wrong ), $bad );
		}

		return $cases;
	}

	/**
	 * @return array<string, array{string, string|null, mixed, 3?: array<string, int>}>
	 */
	public static function numbers(): array {
		$number = static fn( string $limits = '', string $more = '' ): string => '"type": "number", "constraints": {' . $limits . '}' . $more;
		$units  = static fn( string $limits = '' ): string => $number( $limits, ', ' . self::UNITS );
		$amount = static fn( string $limits = '' ): string => '"type": "amount", "constraints": {' . $limits . '}, ' . sprintf( self::SERVICE, 'answer' );
		$half   = '"min": "0.5", "max": "2.5", "step": "0.5", "scale": 1';
		$cases  = array(
			'no number'                             => array( $number(), null, null ),
			'an empty number'                       => array( $number( '"min": "1"' ), '""', null ),
			'space instead of a number'             => array( $number(), '" "', null ),
			'zero is a number'                      => array( $number( more: ', "required": true, ' . sprintf( self::SERVICE, 'catalog' ) ), '"0"', '0', array( 'service' => 500 ) ),
			'an empty required number'              => array( $number( more: ', "required": true' ), '""', array( 'required q' ) ),
			'a number has one text'                 => array( $number(), '" 2.50 "', '2.5' ),
			'zero has one text'                     => array( $number(), '"-0.000"', '0' ),
			'below zero'                            => array( $number( '"min": "-2", "max": "-1", "step": "0.25"' ), '"-1.75"', '-1.75' ),
			'the least number'                      => array( $number( $half ), '"0.5"', '0.5' ),
			'the greatest number'                   => array( $number( $half ), '"2.5"', '2.5' ),
			'less than the least'                   => array( $number( $half ), '"0.4"', array( 'out_of_range q' ) ),
			'more than the greatest'                => array( $number( $half ), '"2.6"', array( 'out_of_range q' ) ),
			'between two steps'                     => array( $number( $half ), '"1.7"', array( 'invalid_step q' ) ),
			'steps start at the least'              => array( $number( '"min": "1", "step": "3"' ), '"7"', '7' ),
			'a multiple of the step is not a step'  => array( $number( '"min": "1", "step": "3"' ), '"6"', array( 'invalid_step q' ) ),
			'steps without a least start at zero'   => array( $number( '"step": "3"' ), '"-6"', '-6' ),
			'a step that floats cannot hit'         => array( $number( '"min": "0", "max": "1", "step": "0.1"' ), '"0.3"', '0.3' ),
			'too many decimals'                     => array( $number( '"scale": 1' ), '"0.55"', array( 'invalid_format q' ) ),
			'zeros are no decimals'                 => array( $number( '"scale": 1' ), '"0.500"', '0.5' ),
			'whole numbers only'                    => array( $number( '"scale": 0' ), '"1.5"', array( 'invalid_format q' ) ),
			'six decimals are the most'             => array( $number(), '"0.000001"', '0.000001' ),
			'seven decimals'                        => array( $number(), '"0.0000001"', array( 'invalid_format q' ) ),
			'the largest number'                    => array( $number(), '"999999999999.999999"', '999999999999.999999' ),
			'a number that is too large to compare' => array( $number(), '"1000000000000"', array( 'out_of_range q' ) ),

			'units are bought'                      => array( $units( '"min": "0", "max": "9"' ), '"3"', '3', array( 'service' => 3000 ) ),
			'no units buy nothing'                  => array( $units( '"min": "0", "max": "9"' ), '"0"', '0' ),
			'no answer buys no units'               => array( $units(), null, null ),
			'half a unit'                           => array( $units(), '"1.5"', array( 'invalid_step q' ) ),
			'a whole number of units with decimals' => array( $units(), '"2.0"', '2', array( 'service' => 2000 ) ),
			'fewer units than none'                 => array( $units(), '"-1"', array( 'out_of_range q' ) ),
			'more units than a float could count'   => array( $units(), '"999999999999"', '999999999999', array( 'service' => 999999999999000 ) ),

			'an amount'                             => array( $amount( '"min": "5", "max": "100"' ), '"12.50"', '12.5', array( 'service' => 1250 ) ),
			'an amount of zero'                     => array( $amount(), '"0"', '0', array( 'service' => 0 ) ),
			'no amount'                             => array( $amount(), '""', null ),
			'an amount below the least'             => array( $amount( '"min": "5"' ), '"4.99"', array( 'out_of_range q' ) ),
			'an amount below zero'                  => array( $amount(), '"-1"', array( 'out_of_range q' ) ),
			'a part of a cent'                      => array( $amount(), '"1.005"', array( 'invalid_format q' ) ),
		);

		foreach ( array( '1,5', '1.234,5', '1 000', '+1', '1.', '.5', '01', '1e3', '1_000', 'NaN', 'INF', '１', '−1', '1-', '--1', "1\u{0}", '12abc' ) as $wrong ) {
			$cases[ "no number: $wrong" ] = array( $number(), (string) json_encode( $wrong ), array( 'invalid_format q' ) );
		}

		return $cases;
	}

	/**
	 * @return array<string, array{string, string|null, mixed, 3?: array<string, int>}>
	 */
	public static function choices(): array {
		$bought = array( 'red' => 250 );
		$cases  = array();

		foreach ( array( 'select', 'radio', 'swatch' ) as $type ) {
			$field  = "\"type\": \"$type\", " . self::OPTIONS;
			$cases += array(
				"$type: an option with a product" => array( $field, '"red"', 'red', $bought ),
				"$type: an option without one"    => array( $field, '"green"', 'green' ),
				"$type: nothing"                  => array( $field, null, null ),
				"$type: an empty answer"          => array( $field, '""', null ),
				"$type: nothing where required"   => array( "$field, \"required\": true", '""', array( 'required q' ) ),
				"$type: an unknown option"        => array( $field, '"pink"', array( 'unknown_option q' ) ),
				"$type: a label instead of an ID" => array( $field, '"Red"', array( 'unknown_option q' ) ),
				"$type: a hidden option"          => array( $field, '"blue"', array( 'hidden_option q' ) ),
				"$type: two options"              => array( $field, '["red", "green"]', array( 'multiple_answers q' ) ),
				"$type: a list with one option"   => array( $field, '["red"]', array( 'multiple_answers q' ) ),
				"$type: an empty list"            => array( $field, '[]', null ),
				"$type: true"                     => array( $field, 'true', array( 'malformed_input q' ) ),
			);
		}

		foreach ( array( 'checkboxes', 'multiselect', 'images' ) as $type ) {
			$field  = "\"type\": \"$type\", " . self::OPTIONS;
			$two    = "$field, \"constraints\": {\"minSelected\": 2, \"maxSelected\": 2}";
			$cases += array(
				"$type: options in their order"     => array( $field, '["white", "red"]', array( 'red', 'white' ), $bought ),
				"$type: one option"                 => array( $field, '["green"]', array( 'green' ) ),
				"$type: nothing"                    => array( $field, null, null ),
				"$type: an empty list"              => array( $field, '[]', null ),
				"$type: an empty text"              => array( $field, '""', null ),
				"$type: an empty list where needed" => array( "$field, \"required\": true", '[]', array( 'required q' ) ),
				"$type: an option twice"            => array( $field, '["red", "red"]', array( 'multiple_answers q' ) ),
				"$type: an unknown option"          => array( $field, '["red", "pink"]', array( 'unknown_option q' ) ),
				"$type: a hidden option"            => array( $field, '["red", "blue"]', array( 'hidden_option q' ) ),
				"$type: an empty option"            => array( $field, '[""]', array( 'unknown_option q' ) ),
				"$type: a text instead of a list"   => array( $field, '"red"', array( 'malformed_input q' ) ),
				"$type: true"                       => array( $field, 'true', array( 'malformed_input q' ) ),
				"$type: exactly two"                => array( $two, '["green", "red"]', array( 'red', 'green' ), $bought ),
				"$type: one of two"                 => array( $two, '["green"]', array( 'selection_count q' ) ),
				"$type: three of two"               => array( $two, '["green", "red", "white"]', array( 'selection_count q' ) ),
				"$type: none of two where optional" => array( $two, '[]', null ),
			);
		}

		$toggle = '"type": "toggle", ' . sprintf( self::SERVICE, 'catalog' );

		return $cases + array(
			'on'                  => array( $toggle, 'true', true, array( 'service' => 500 ) ),
			'off buys nothing'    => array( $toggle, 'false', false ),
			'neither on nor off'  => array( $toggle, null, null ),
			'off where required'  => array( "$toggle, \"required\": true", 'false', array( 'required q' ) ),
			'on as a text'        => array( $toggle, '"1"', array( 'malformed_input q' ) ),
			'on as an empty text' => array( $toggle, '""', array( 'malformed_input q' ) ),
			'on as a list'        => array( $toggle, '["1"]', array( 'malformed_input q' ) ),
		);
	}

	/**
	 * What no form sends.
	 *
	 * @return array<string, array{string, string|null, mixed}>
	 */
	public static function forgeries(): array {
		$cases = array();

		foreach ( self::every_type() as $type => list( $field ) ) {
			foreach ( array( 'null', '5', '1.5', '{}', '{"value": "red"}', '[["red"]]', '[1]', '[null]' ) as $wrong ) {
				$cases[ "$type: $wrong" ] = array( $field, $wrong, self::MALFORMED );
			}

			if ( ! str_contains( $field, '"options"' ) ) {
				$cases[ "$type: a list" ] = array( $field, '["1"]', array( 'malformed_input q' ) );
			}
		}

		foreach ( array( 'text', 'textarea', 'email', 'url', 'number', 'amount' ) as $type ) {
			$cases[ "$type: true" ] = array( $cases[ "$type: 5" ][0], 'true', array( 'malformed_input q' ) );
		}

		return $cases;
	}

	/**
	 * Every type of field with a valid answer that is not empty, and what it buys.
	 *
	 * @return array<string, array{string, string, array<string, int>}>
	 */
	public static function every_type(): array {
		$service = ', ' . sprintf( self::SERVICE, 'catalog' );
		$options = ', ' . self::OPTIONS;
		$one     = array( 'service' => 500 );
		$red     = array( 'red' => 250 );

		return array(
			'text'        => array( "\"type\": \"text\"$service", '"x"', $one ),
			'textarea'    => array( "\"type\": \"textarea\"$service", '"x\ny"', $one ),
			'email'       => array( "\"type\": \"email\"$service", '"alex@shop.test"', $one ),
			'url'         => array( "\"type\": \"url\"$service", '"https://shop.test"', $one ),
			'number'      => array( '"type": "number", ' . self::UNITS, '"1"', array( 'service' => 1000 ) ),
			'amount'      => array( '"type": "amount", ' . sprintf( self::SERVICE, 'answer' ), '"2"', array( 'service' => 200 ) ),
			'toggle'      => array( "\"type\": \"toggle\"$service", 'true', $one ),
			'select'      => array( "\"type\": \"select\"$options", '"red"', $red ),
			'radio'       => array( "\"type\": \"radio\"$options", '"red"', $red ),
			'swatch'      => array( "\"type\": \"swatch\"$options", '"red"', $red ),
			'checkboxes'  => array( "\"type\": \"checkboxes\"$options", '["red"]', $red ),
			'multiselect' => array( "\"type\": \"multiselect\"$options", '["red"]', $red ),
			'images'      => array( "\"type\": \"images\"$options", '["red"]', $red ),
		);
	}

	/**
	 * Rules treat all types alike: what they hide or disable neither has an answer nor buys anything.
	 *
	 * @param array<string, int> $lines
	 */
	#[DataProvider( 'every_type' )]
	public function test_rules_on_a_field( string $field, string $given, array $lines ): void {
		$paid = array( 'host' => 8000 ) + $lines;

		$this->assertSame( array( array(), $paid ), $this->outcome( $field, $given ) );
		$this->assertSame( array( array( 'inactive_answer q' ), array() ), $this->outcome( $field, $given, '{"hide": {"field": "q"}}' ) );
		$this->assertSame( array( array( 'inactive_answer q' ), array() ), $this->outcome( $field, $given, '{"disable": {"field": "q"}}' ) );
		$this->assertSame( array( array(), $paid ), $this->outcome( $field, $given, '{"require": {"field": "q"}}' ) );
		$this->assertSame( array( array( 'required q' ), array() ), $this->outcome( $field, null, '{"require": {"field": "q"}}' ) );
		$this->assertSame( array( array( 'no_valid_choice q' ), array() ), $this->outcome( $field, null, '{"require": {"field": "q"}}, {"disable": {"field": "q"}}' ), 'Nobody can meet both' );
		$this->assertSame( array( array(), array( 'host' => 8000 ) ), $this->outcome( "$field, \"required\": true", null, '{"hide": {"field": "q"}}' ), 'What is hidden is not required' );
		$this->assertSame( array( array( 'inactive_answer q' ), array() ), $this->outcome( "$field, \"visible\": false", $given ), 'Withdrawn by the merchant' );

		// The client has no say in what an answer costs.
		$this->assertSame( array( 'unexpected_property unitPrice' ), $this->issues( $this->answered( $field, $given, more: ', {"op": "add", "path": "/unitPrice", "value": 1}' ) ) );
		$this->assertSame( self::MALFORMED, $this->issues( $this->answered( $field, "{\"value\": $given, \"unitPrice\": 1}" ) ) );
	}

	/**
	 * @param list<string> $codes
	 */
	#[DataProvider( 'option_rules' )]
	public function test_rules_on_an_option( string $type, string $given, string $effects, array $codes, string $more = '' ): void {
		$this->assertSame( $codes, $this->outcome( "\"type\": \"$type\", " . self::OPTIONS . $more, $given, $effects )[0] );
	}

	/**
	 * @return array<string, array{string, string, string, list<string>, 4?: string}>
	 */
	public static function option_rules(): array {
		$hide     = static fn( string $option ): string => '{"hide": {"field": "q", "option": "' . $option . '"}}';
		$disable  = static fn( string $option ): string => '{"disable": {"field": "q", "option": "' . $option . '"}}';
		$all      = $hide( 'red' ) . ', ' . $disable( 'green' ) . ', ' . $hide( 'white' );
		$required = ', "required": true';
		$cases    = array();

		foreach ( array(
			'select'      => array( '"red"', '"green"' ),
			'radio'       => array( '"red"', '"green"' ),
			'swatch'      => array( '"red"', '"green"' ),
			'checkboxes'  => array( '["red", "white"]', '["green"]' ),
			'multiselect' => array( '["red", "white"]', '["green"]' ),
			'images'      => array( '["red", "white"]', '["green"]' ),
		) as $type => list( $red, $green ) ) {
			$cases += array(
				"$type: a hidden option"             => array( $type, $red, $hide( 'red' ), array( 'inactive_answer q' ) ),
				"$type: a disabled option"           => array( $type, $red, $disable( 'red' ), array( 'inactive_answer q' ) ),
				"$type: another option"              => array( $type, $green, $hide( 'red' ) . ', ' . $disable( 'white' ), array() ),
				"$type: no option is left"           => array( $type, '""', $all, array( 'no_valid_choice q' ), $required ),
				"$type: no option is left to refuse" => array( $type, '""', $all, array() ),
				"$type: withdrawn comes first"       => array( $type, str_replace( 'red', 'blue', $red ), $hide( 'blue' ), array( 'hidden_option q' ) ),
			);
		}

		return $cases + array(
			'one option is left where two are needed'   => array( 'checkboxes', '["green"]', $hide( 'red' ) . ', ' . $disable( 'white' ), array( 'no_valid_choice q' ), $required . ', "constraints": {"minSelected": 2}' ),
			'two options are left where two are needed' => array( 'checkboxes', '["green", "red"]', $disable( 'white' ), array(), $required . ', "constraints": {"minSelected": 2}' ),
		);
	}

	/**
	 * Allowlists and ranges of several rules leave what all of them allow. Products of a slot, with two ends chosen from three.
	 *
	 * @param list<string> $codes
	 */
	#[DataProvider( 'slot_rules' )]
	public function test_rules_on_a_slot( string $effects, array $codes ): void {
		$plan = Workbench::plan( 'G01', '[{"op": "replace", "path": "/rules", "value": [{"id": "r", "when": {"isSet": {"host": "quantity"}}, "then": [' . $effects . ']}]}, {"op": "replace", "path": "/nodes/1/units", "value": {"per": "host", "min": 1, "max": 9, "step": 1, "default": 1}}]', '[{"op": "replace", "path": "/answers", "value": {"source": "alpha"}}, {"op": "replace", "path": "/choices", "value": [{"path": "lead", "productId": 200, "variationId": 201, "units": 2}]}]' );

		$this->assertSame( $codes, Workbench::codes( $plan ) );
	}

	/**
	 * @return array<string, array{string, list<string>}>
	 */
	public static function slot_rules(): array {
		$allow   = static fn( string $ids ): string => "{\"allowOnly\": {\"slot\": \"lead\", \"products\": [$ids]}}";
		$exclude = static fn( string $ids ): string => "{\"exclude\": {\"slot\": \"lead\", \"products\": [$ids]}}";
		$units   = static fn( string $range ): string => "{\"units\": {\"slot\": \"lead\", $range}}";

		return array(
			'allowed'                    => array( $allow( '201, 202' ), array() ),
			'not allowed'                => array( $allow( '202' ), array( 'incompatible_choice lead' ) ),
			'allowed by one of two'      => array( $allow( '201, 203' ) . ', ' . $allow( '202, 203' ), array( 'incompatible_choice lead' ) ),
			'allowed by both'            => array( $allow( '201, 203' ) . ', ' . $allow( '201, 202' ), array() ),
			'allowed and excluded'       => array( $allow( '201, 202' ) . ', ' . $exclude( '201' ), array( 'incompatible_choice lead' ) ),
			'another one excluded'       => array( $exclude( '202' ), array() ),
			'nothing is left'            => array( $allow( '201, 202' ) . ', ' . $exclude( '201, 202' ), array( 'no_valid_choice lead' ) ),
			'units inside the range'     => array( $units( '"min": 2, "max": 2' ), array() ),
			'too few units'              => array( $units( '"min": 3' ), array( 'quantity_range lead' ) ),
			'too many units'             => array( $units( '"max": 1' ), array( 'quantity_range lead' ) ),
			'ranges that share no units' => array( $units( '"min": 2' ) . ', ' . $units( '"max": 1' ), array( 'no_valid_choice lead' ) ),
			'disabled'                   => array( '{"disable": {"slot": "lead"}}', array( 'inactive_answer lead' ) ),
			'hidden'                     => array( '{"hide": {"slot": "lead"}}', array( 'inactive_answer lead' ) ),
		);
	}

	/**
	 * There is nothing to answer, nothing to buy and nothing to record.
	 */
	#[DataProvider( 'displays' )]
	public function test_a_display_node_is_only_shown( string $display ): void {
		$node  = '{"id": "note", "kind": "display", "label": "Note", ' . $display . '}';
		$plan  = $this->answered( '"type": "text"', '"x"', '', $node );
		$views = static fn( Plan $plan ): array => array_column( $plan->controls, 'visible', 'path' );

		$this->assertInstanceOf( Plan::class, $plan );
		$this->assertSame( array(), Workbench::codes( $plan ) );
		$this->assertSame( array( 'q' ), array_column( $plan->answers, 'path' ) );
		$this->assertSame( array( 'host' ), array_column( $plan->lines, 'path' ) );
		$this->assertTrue( $views( $plan )['note'] );

		foreach ( array( '"x"', '""', 'false', '[]' ) as $given ) {
			$this->assertSame( array( 'unknown_node answers/note' ), $this->issues( $this->answered( '"type": "text"', '"x"', '', $node, ', {"op": "add", "path": "/answers/note", "value": ' . $given . '}' ) ) );
		}

		$hidden = $this->answered( '"type": "text"', '"x"', '{"hide": {"field": "note"}}', $node );
		$this->assertInstanceOf( Plan::class, $hidden );
		$this->assertSame( array( array(), false ), array( Workbench::codes( $hidden ), $views( $hidden )['note'] ) );

		foreach ( array( '{"require": {"field": "note"}}', '{"disable": {"field": "note"}}' ) as $effect ) {
			$this->assertSame( array( 'invalid_reference rules/0/then' ), $this->publication( '"type": "text"', $effect, $node ) );
		}
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function displays(): array {
		return array(
			'heading'   => array( '"type": "heading", "content": "Read this"' ),
			'paragraph' => array( '"type": "paragraph", "content": "Read this"' ),
			'image'     => array( '"type": "image", "imageId": 7' ),
			'html'      => array( '"type": "html", "content": "<b>Read this</b>"' ),
			'separator' => array( '"type": "separator"' ),
			'section'   => array( '"type": "section"' ),
		);
	}

	/**
	 * @param list<string> $expected
	 */
	#[DataProvider( 'fields_to_publish' )]
	public function test_a_field_that_no_answer_can_fill_is_not_published( string $field, array $expected ): void {
		$this->assertSame( $expected, $this->publication( $field ) );
	}

	/**
	 * @return array<string, array{string, list<string>}>
	 */
	public static function fields_to_publish(): array {
		$units  = static fn( string $limits, string $more = '' ): string => '"type": "number", "constraints": {' . $limits . '}, ' . self::UNITS . $more;
		$amount = static fn( string $limits, string $more = '' ): string => '"type": "amount", "constraints": {' . $limits . '}, ' . sprintf( self::SERVICE, 'answer' ) . $more;
		$none   = array( 'unreachable nodes/0/constraints' );
		$wrong  = array( 'invalid_default nodes/0/default' );

		return array(
			'units on halves'                        => array( $units( '"min": "0.5", "step": "0.5"' ), array() ),
			'units that are never whole'             => array( $units( '"min": "0.5", "step": "1"' ), $none ),
			'units that are whole after the range'   => array( $units( '"min": "0.25", "max": "1.5", "step": "0.25", "scale": 2' ), array() ),
			'units that stop before a whole one'     => array( $units( '"min": "0.25", "max": "0.75", "step": "0.25", "scale": 2' ), $none ),
			'units with steps beyond every number'   => array( $units( '"min": "0.5", "step": "999999999999.999999"' ), $none ),
			'units below none'                       => array( $units( '"min": "-5", "max": "-1"' ), $none ),
			'units from below none'                  => array( $units( '"min": "-5", "max": "2", "step": "3"' ), array() ),
			'half a unit as default'                 => array( $units( '', ', "default": "1.5"' ), $wrong ),
			'no units as default'                    => array( $units( '', ', "default": "0"' ), array() ),
			'the same number without units'          => array( '"type": "number", "constraints": {"min": "0.5", "step": "1"}, "default": "1.5"', array() ),
			'amounts below zero'                     => array( $amount( '"max": "-1"' ), $none ),
			'an amount below zero as default'        => array( $amount( '"min": "-1"', ', "default": "-1"' ), $wrong ),
			'an amount with cents as default'        => array( $amount( '', ', "default": "2.5"' ), array() ),
			'an amount that nothing charges'         => array( '"type": "amount"', array( 'invalid_reference nodes/0/bindings' ) ),
			'an amount for something else'           => array( '"type": "amount", ' . sprintf( self::SERVICE, 'catalog' ), array( 'invalid_reference nodes/0/bindings' ) ),
			'an amount for something to ship'        => array( str_replace( '"virtual"', '"loose"', $amount( '' ) ), array( 'invalid_reference nodes/0/bindings/0/fulfillment' ) ),
			'a required choice with too few options' => array( '"type": "checkboxes", "required": true, "constraints": {"minSelected": 4}, ' . self::OPTIONS, array( 'unreachable nodes/0/constraints/minSelected' ) ),
			'a default with too few options'         => array( '"type": "images", "constraints": {"minSelected": 2}, "default": ["red"], ' . self::OPTIONS, $wrong ),
			'a default of a hidden swatch'           => array( '"type": "swatch", "default": "blue", ' . self::OPTIONS, $wrong ),
			'a default that is no address'           => array( '"type": "url", "default": "shop.test"', $wrong ),
		);
	}

	public function test_a_rule_that_leaves_too_few_options_is_a_dead_end(): void {
		$field = '"type": "checkboxes", "required": true, "constraints": {"minSelected": 3}, ' . self::OPTIONS;

		$other = '{"id": "size", "kind": "field", "type": "radio", "label": "Size", "options": [{"id": "small", "label": "Small", "outcome": "none"}, {"id": "large", "label": "Large", "outcome": "none"}]}';

		$this->assertSame( array(), $this->publication( $field, nodes: $other ) );
		$this->assertSame( array( 'unreachable nodes/1/options/1' ), $this->publication( $field, '{"disable": {"field": "q", "option": "red"}}', $other, '{"eq": [{"field": "size"}, "large"]}' ) );
	}

	/** Dollars have cents, yen have none, dinars have three decimals. */
	public function test_an_amount_has_the_decimals_of_the_currency(): void {
		$field = self::every_type()['amount'][0];
		$codes = fn( string $given, string $currency, int $decimals ): array => $this->issues( $this->answered( $field, $given, prices: new PriceContext( $currency, $decimals ) ) );

		$this->assertSame( array( array( 'invalid_format q' ), array(), array() ), array( $codes( '"1.5"', 'JPY', 0 ), $codes( '"1.0"', 'JPY', 0 ), $codes( '"1.005"', 'KWD', 3 ) ) );
	}

	/** As in Unicode Standard Annex 29, whatever library this PHP was built with. */
	public function test_characters_are_counted_as_people_see_them(): void {
		$texts = array(
			"\r\n"                                       => 1,
			"\n\r"                                       => 2,
			"\n\u{301}"                                  => 2,
			'abc'                                        => 3,
			"\u{E9}"                                     => 1,
			'a' . str_repeat( "\u{301}", 20 )            => 1,
			"\u{1F1E9}\u{1F1EA}\u{1F1EB}\u{1F1F7}"       => 2,
			"\u{1F1E9}\u{1F1EA}\u{1F1EB}"                => 2,
			"\u{1F44B}\u{1F3FD}"                         => 1,
			"\u{2764}\u{FE0F}\u{200D}\u{1F525}"          => 1,
			"\u{1F468}\u{200D}\u{1F469}\u{1F467}"        => 2,
			"\u{1F468}\u{200D}\u{200D}\u{1F469}"         => 2,
			"\u{1F3F4}\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F}" => 1,
			"1\u{FE0F}\u{20E3}"                          => 1,
			"a\u{200D}b"                                 => 2,
			"a\u{200B}b"                                 => 3,
			"\u{1112}\u{1161}\u{11AB}\u{AE00}"           => 2,
			"\u{915}\u{94D}\u{937}\u{94D}\u{92E}\u{947}" => 1,
			"\u{915}\u{94D}\u{200C}\u{937}"              => 2,
			"\u{928}\u{92E}\u{938}\u{94D}\u{924}\u{947}" => 3,
			"\u{E01}\u{E33}"                             => 1,
			"\u{600}1\u{600}"                            => 2,
			str_repeat( "\u{915}\u{94D}", 20000 )        => 1,
		);

		foreach ( $texts as $text => $count ) {
			$this->assertSame( $count, AnswerCheck::graphemes( (string) $text ), substr( (string) json_encode( $text ), 0, 80 ) );
		}
	}

	/**
	 * @param string $field   Properties of the field q besides ID and kind.
	 * @param string $effects Of a rule that always holds.
	 * @param string $nodes   One more node.
	 * @param string $more    Further changes of the selection.
	 * @return Plan|list<string> Issues when it is no selection.
	 */
	private function answered( string $field, ?string $given, string $effects = '', string $nodes = '', string $more = '', ?PriceContext $prices = null ): Plan|array {
		try {
			return Workbench::plan( 'C01', $this->changes( $field, $effects, $nodes ), '[{"op": "replace", "path": "/choices", "value": []}, {"op": "replace", "path": "/answers", "value": ' . ( null === $given ? '{}' : "{\"q\": $given}" ) . '}' . $more . ']', prices: $prices );
		} catch ( InvalidInput $error ) {
			return array_map( static fn( Issue $issue ): string => "{$issue->error->value} {$issue->path}", $error->issues );
		}
	}

	private function changes( string $field, string $effects, string $nodes, string $when = '{"isSet": {"host": "quantity"}}' ): string {
		return '[{"op": "replace", "path": "/nodes", "value": [{"id": "q", "kind": "field", "label": "Question", ' . $field . '}' . ( '' === $nodes ? '' : ", $nodes" ) . ']}'
			. ( '' === $effects ? '' : ', {"op": "add", "path": "/rules/-", "value": {"id": "r", "when": ' . $when . ', "then": [' . $effects . ']}}' ) . ']';
	}

	/**
	 * @param Plan|list<string> $result
	 * @return list<string>
	 */
	private function issues( Plan|array $result ): array {
		return $result instanceof Plan ? Workbench::codes( $result ) : $result;
	}

	/**
	 * @return array{list<string>, array<string, int>} Issues, and amounts by path.
	 */
	private function outcome( string $field, ?string $given, string $effects = '' ): array {
		$plan = $this->answered( $field, $given, $effects );

		return array( $this->issues( $plan ), $plan instanceof Plan ? Workbench::amounts( $plan ) : array() );
	}

	/**
	 * @return list<string> What speaks against publishing.
	 */
	private function publication( string $field, string $effects = '', string $nodes = '', string $when = '{"isSet": {"host": "quantity"}}' ): array {
		$document = Vectors::patch( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}, json_decode( $this->changes( $field, $effects, $nodes, $when ), false, 32, JSON_THROW_ON_ERROR ) );

		return array_map( static fn( Issue $issue ): string => "{$issue->error->value} {$issue->path}", ( new Publication() )->check( Definition::from_data( $document ) ) );
	}
}
