<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\ReferenceKind;

/** Which definitions in force have a product as a part, whatever the link: in a slot or a box, or behind an answer. */
final readonly class PartsInForce {
	public function __construct( private Database $database ) {}

	/**
	 * @param non-empty-list<int> $product_ids Of variations the parent.
	 * @return array<int, array<string, array{int, string}>> Published revision and title by key, by product.
	 */
	public function of( array $product_ids ): array {
		$found = array();
		$rows  = $this->database->rows(
			'SELECT DISTINCT r.object_id, d.definition_key, d.published_revision, d.title FROM %i r JOIN %i d ON d.id = r.definition_id AND d.published_revision = r.revision
			WHERE d.status = %s AND r.kind = %s AND r.occurrence NOT LIKE %s AND r.object_id IN (%d' . str_repeat( ', %d', count( $product_ids ) - 1 ) . ') ORDER BY d.definition_key',
			Database::table( 'refs' ),
			Database::table( 'definitions' ),
			DefinitionStatus::Published->value,
			ReferenceKind::Product->value,
			'targets/%',
			...$product_ids
		);

		foreach ( $rows as $row ) {
			$found[ (int) $row['object_id'] ][ (string) $row['definition_key'] ] = array( (int) $row['published_revision'], (string) $row['title'] );
		}

		return $found;
	}
}
