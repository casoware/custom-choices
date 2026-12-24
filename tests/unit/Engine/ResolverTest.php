<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Scope;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Resolver;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which definitions apply to a host, and which one gives way to another. */
final class ResolverTest extends TestCase {
	private const STORE    = '{"all":true}';
	private const TYPE     = '{"productType":"variable"}';
	private const CATEGORY = '{"category":20}';
	private const TAG      = '{"tag":30}';
	private const PRODUCT  = '{"productId":100}';
	private const BLACK    = '{"variationId":101}';

	/**
	 * @return array<string, array{list<Scope>, string}>
	 */
	public static function rules(): array {
		return array(
			'by priority, then by key'                    => array( array( self::scope( 'b' ), self::scope( 'c', priority: -1 ), self::scope( 'a' ), self::scope( 'B' ) ), 'c@1+B@1+a@1+b@1' ),
			'every kind of target'                        => array( array( self::scope( 'a' ), self::scope( 'b', self::TYPE ), self::scope( 'c', self::CATEGORY ), self::scope( 'd', self::TAG ), self::scope( 'e', self::PRODUCT ), self::scope( 'f', self::BLACK ) ), 'a@1+b@1+c@1+d@1+e@1+f@1' ),
			'a parent category'                           => array( array( self::scope( 'a', '{"category":10}' ) ), 'a@1' ),
			'other targets'                               => array( array( self::scope( 'a', '{"category":11}' ), self::scope( 'b', '{"tag":20}' ), self::scope( 'c', '{"productType":"simple"}' ), self::scope( 'd', '{"productId":101}' ), self::scope( 'e', '{"variationId":102}' ) ), '' ),
			'properties of one target hold together'      => array( array( self::scope( 'a', '{"productId":100,"tag":30}' ), self::scope( 'b', '{"productId":100,"tag":31}' ), self::scope( 'c', '{"all":true,"category":11}' ) ), 'a@1' ),
			'a definition with two fitting targets is there once' => array( array( self::scope( 'a', self::PRODUCT . ',' . self::STORE . ',' . self::TAG ) ), 'a@1' ),
			'an exclusion wins over a narrower target'    => array( array( self::scope( 'a', self::BLACK, self::TAG ), self::scope( 'b', self::PRODUCT, self::BLACK ), self::scope( 'c', self::STORE, '{"tag":31}' ) ), 'c@1' ),
			'a replacement at each width'                 => array( array( self::scope( 'wide' ), self::scope( 'z', self::BLACK, replaces: 'wide' ) ), 'z@1' ),
			'it has its own place'                        => array( array( self::scope( 'wide', priority: -5 ), self::scope( 'm' ), self::scope( 'z', self::PRODUCT, replaces: 'wide' ) ), 'm@1+z@1' ),
			'a replacement of a definition that is not there' => array( array( self::scope( 'wide', '{"tag":31}' ), self::scope( 'z', replaces: 'wide' ), self::scope( 'y', replaces: 'gone' ) ), 'y@1+z@1' ),
			'an excluded replacement replaces nothing'    => array( array( self::scope( 'wide' ), self::scope( 'z', self::PRODUCT, self::BLACK, replaces: 'wide' ) ), 'wide@1' ),
			'the variation wins over the product'         => array( array( self::scope( 'wide' ), self::scope( 'a', self::PRODUCT, priority: -9, replaces: 'wide' ), self::scope( 'z', self::BLACK, replaces: 'wide' ) ), 'z@1' ),
			'the product wins over a category'            => array( array( self::scope( 'wide' ), self::scope( 'a', self::CATEGORY, priority: -9, replaces: 'wide' ), self::scope( 'z', self::PRODUCT, replaces: 'wide' ) ), 'z@1' ),
			'a tag wins over the product type'            => array( array( self::scope( 'wide' ), self::scope( 'a', self::TYPE, priority: -9, replaces: 'wide' ), self::scope( 'z', self::TAG, replaces: 'wide' ) ), 'z@1' ),
			'the product type wins over the store'        => array( array( self::scope( 'wide' ), self::scope( 'a', priority: -9, replaces: 'wide' ), self::scope( 'z', self::TYPE, replaces: 'wide' ) ), 'z@1' ),
			'the narrowest target of a definition counts' => array( array( self::scope( 'wide' ), self::scope( 'a', self::CATEGORY, priority: -9, replaces: 'wide' ), self::scope( 'z', self::STORE . ',' . self::PRODUCT, replaces: 'wide' ) ), 'z@1' ),
			'at the same width the lower priority wins'   => array( array( self::scope( 'wide' ), self::scope( 'a', self::CATEGORY, priority: 2, replaces: 'wide' ), self::scope( 'z', self::TAG, priority: 1, replaces: 'wide' ) ), 'z@1' ),
			'at the same width and priority nobody wins'  => array( array( self::scope( 'wide' ), self::scope( 'a', self::CATEGORY, replaces: 'wide' ), self::scope( 'z', self::TAG, replaces: 'wide' ) ), 'ambiguous_replacement a/replaces, ambiguous_replacement z/replaces' ),
			'one that would lose anyway does no harm'     => array( array( self::scope( 'wide' ), self::scope( 'a', replaces: 'wide' ), self::scope( 'b', replaces: 'wide' ), self::scope( 'z', self::TAG, replaces: 'wide' ) ), 'z@1' ),
			'the replacement of a replacement'            => array( array( self::scope( 'wide' ), self::scope( 'm', self::TAG, replaces: 'wide' ), self::scope( 'z', self::PRODUCT, replaces: 'm' ) ), 'z@1' ),
			'the replacement of one that lost'            => array( array( self::scope( 'wide' ), self::scope( 'm', self::TYPE, replaces: 'wide' ), self::scope( 'n', self::TAG, replaces: 'wide' ), self::scope( 'z', self::BLACK, replaces: 'm' ) ), 'n@1' ),
			'a circle leaves nothing to sell'             => array( array( self::scope( 'a', replaces: 'b' ), self::scope( 'b', replaces: 'c' ), self::scope( 'c', replaces: 'a' ), self::scope( 'd', replaces: 'a' ), self::scope( 'e' ) ), 'cycle a/replaces, cycle b/replaces, cycle c/replaces' ),
			'a circle that does not close at this host'   => array( array( self::scope( 'a', replaces: 'b' ), self::scope( 'b', '{"tag":31}', replaces: 'a' ) ), 'a@1' ),
		);
	}

	/**
	 * @param list<Scope> $scopes
	 */
	#[DataProvider( 'rules' )]
	public function test_what_applies_to_the_black_cable( array $scopes, string $expected ): void {
		$host = new HostProfile( 100, 101, 'variable', array( 20, 10 ), array( 30 ) );

		foreach ( array( $scopes, array_reverse( $scopes ) ) as $order ) {
			$set = ( new Resolver( $order ) )->resolve( $host );
			$this->assertSame( $expected, array() === $set->issues ? $set->key() : implode( ', ', array_map( static fn( Issue $issue ): string => "{$issue->error->value} {$issue->path}", $set->issues ) ) );
		}
	}

	public function test_a_target_for_a_variation_waits_for_the_choice(): void {
		$resolver = new Resolver( array( self::scope( 'wide' ), self::scope( 'black', '{"productId":100,"variationId":101}', replaces: 'wide' ), self::scope( 'other', self::STORE, self::BLACK ) ) );
		$host     = new HostProfile( 100 );

		$this->assertSame( array( 'other@1+wide@1', 'black@1', 'other@1+wide@1' ), array_map( static fn( ?int $variation ): string => $resolver->resolve( $host->with_variation( $variation ) )->key(), array( null, 101, 102 ) ) );
	}

	public function test_a_scope_says_the_same_as_its_document(): void {
		$targets  = json_decode( '{"include":[' . self::STORE . ',{"productId":100,"variationId":101,"category":20,"tag":30,"productType":"variable"}],"exclude":[' . self::BLACK . ']}' );
		$document = clone Vectors::read( 'definitions.json' )->definitions->{'cable@7'};

		foreach ( array( compact( 'targets' ), compact( 'targets' ) + array( 'priority' => -3, 'replaces' => 'wide' ) ) as $changes ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
			$definition = Definition::from_data( (object) ( $changes + get_object_vars( $document ) ) );
			$this->assertEquals( $definition->scope(), Scope::from_json( $definition->scope()->to_json() ) );
			$this->assertEquals( $definition->scope(), Scope::from_json( $definition->canonical_json() ) );
		}

		// Whatever else is wrong with the document.
		$this->assertEquals( self::scope( 'a' ), Scope::from_json( '{"id":"a","revision":1,"nodes":7,"targets":{"include":[{"all":true}],"exclude":[]}}' ) );

		foreach ( array( '[]', '{"id":"a","revision":1}', '{"id":"a","revision":1,"targets":{"include":[{"product":1}],"exclude":[]}}', '{"id":"a","revi' ) as $broken ) {
			try {
				Scope::from_json( $broken );
				$this->fail( "$broken was read." );
			} catch ( InvalidInput ) {
				continue;
			}
		}
	}

	private static function scope( string $id, string $targets = self::STORE, string $exclude = '', int $priority = 0, ?string $replaces = null ): Scope {
		$replaced = null === $replaces ? '' : ",\"replaces\":\"$replaces\"";

		return Scope::from_json( "{\"id\":\"$id\",\"revision\":1,\"priority\":$priority$replaced,\"targets\":{\"include\":[$targets],\"exclude\":[$exclude]}}" );
	}
}
