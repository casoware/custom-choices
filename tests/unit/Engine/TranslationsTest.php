<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\FieldNode;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use PHPUnit\Framework\TestCase;

final class TranslationsTest extends TestCase {
	public function test_a_definition_speaks_the_language_of_the_shopper(): void {
		$definition = Definition::from_json(
			DefinitionStore::fixture(
				'cable@7',
				array(
					'translations' => (object) array(
						'de_DE' => (object) array(
							'length.label'      => 'Länge',
							'length.long.label' => 'Lang',
							'length.help'       => 'Die Vorlage hat keine Hilfe',
							'gone.label'        => 'Weg',
						),
					),
				)
			)
		);
		$german     = $definition->in_locale( 'de_DE' );
		$nodes      = array_column( $german->nodes, null, 'id' );
		$original   = array_column( $definition->nodes, null, 'id' );

		$this->assertSame( 'Länge', $nodes['length']->label );
		$this->assertInstanceOf( FieldNode::class, $nodes['length'] );
		$this->assertSame( 'Lang', array_column( $nodes['length']->options, 'label', 'id' )['long'] );
		$this->assertSame( '', $nodes['length']->help, 'Only what the original says is translated' );
		$this->assertSame( $original['sleeve']->label, $nodes['sleeve']->label );
		$this->assertSame( array( $definition->canonical_json(), $definition->content_hash() ), array( $german->canonical_json(), $german->content_hash() ), 'A quote does not depend on the language' );
		$this->assertSame( $definition, $definition->in_locale( 'fr_FR' ) );
	}

	public function test_the_reason_of_a_rule_is_translated(): void {
		$definition = Definition::from_json( DefinitionStore::fixture( 'guided@3', array( 'translations' => (object) array( 'de_DE' => (object) array( 'rules.lead-alpha.reason' => 'Nur der schmale Stecker' ) ) ) ) );

		$this->assertSame( 'Nur der schmale Stecker', array_column( $definition->in_locale( 'de_DE' )->rules, 'reason', 'id' )['lead-alpha'] );
	}
}
