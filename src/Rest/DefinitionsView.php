<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\LibraryItem;
use Casoware\CustomChoices\Catalog\LibraryPage;
use Casoware\CustomChoices\Quote\ImpactPage;
use Casoware\CustomChoices\Quote\PriceText;
use Casoware\CustomChoices\Storage\DefinitionState;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Storage\StoredRevision;
use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/** What the routes for definitions say about them. */
final class DefinitionsView {
	/**
	 * @return array<string, mixed>
	 */
	public static function definition( DefinitionState $state ): array {
		return self::head( $state ) + array( 'document' => $state->stored->draft );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function items( LibraryPage $page ): array {
		$stored = array_map( static fn( LibraryItem $item ): StoredDefinition => $item->state->stored, $page->items );
		cache_users( array_values( array_unique( array_filter( array( ...array_column( $stored, 'owner' ), ...array_column( $stored, 'updated_by' ) ) ) ) ) );

		return array_map(
			static fn( LibraryItem $item ): array => self::head( $item->state ) + array(
				'targets'      => array_map( static fn( stdClass $target ): array => array( 'name' => self::target( $target, $page->products, $page->terms ) ) + get_object_vars( $target ), $item->targets ),
				'exclusions'   => $item->exclusions,
				'attachments'  => array(
					'count' => $item->products,
					'more'  => $item->has_more,
				),
				'lastChangeBy' => self::user( $item->state->stored->updated_by ),
			),
			$page->items
		);
	}

	/**
	 * @param list<StoredRevision> $revisions
	 * @return list<array<string, mixed>>
	 */
	public static function revisions( array $revisions, ?int $published ): array {
		cache_users( array_values( array_unique( array_filter( array_column( $revisions, 'author' ) ) ) ) );

		return array_map(
			static fn( StoredRevision $revision ): array => array(
				'revision'    => $revision->revision,
				'author'      => self::person( $revision->author ),
				'createdAt'   => self::time( $revision->created_at ),
				'contentHash' => $revision->content_hash,
				'isPublished' => $revision->revision === $published,
			),
			$revisions
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function impact( ImpactPage $page ): array {
		$text  = new PriceText( $page->prices->decimals );
		$write = static fn( ?int $amount ): ?string => null === $amount ? null : $text->write( $amount );
		$data  = $page->to_array();

		foreach ( $page->rows as $index => $row ) {
			$data['rows'][ $index ]['issues'] = DefinitionsAnswer::issues( $row->issues );
			$data['rows'][ $index ]['prices'] = array_map(
				static fn( array $price ): array => $price + array(
					'beforeText' => $write( $price['before'] ),
					'afterText'  => $write( $price['after'] ),
				),
				$row->prices
			);
		}

		return $data;
	}

	public static function missing( int $product_id ): string {
		/* translators: %d: ID of a product. */
		return sprintf( __( 'Missing product %d', 'casoware-custom-choices' ), $product_id );
	}

	/** Name of a user, empty when nobody is known. */
	public static function user( int $id ): string {
		$user = 0 === $id ? false : get_userdata( $id );

		return false === $user ? '' : $user->display_name;
	}

	/**
	 * What every answer says about a definition.
	 *
	 * @return array<string, mixed>
	 */
	public static function head( DefinitionState $state ): array {
		$stored   = $state->stored;
		$status   = $stored->status;
		$is_alive = DefinitionStatus::Trashed !== $status;

		return array(
			'key'               => $stored->key,
			'title'             => $stored->title,
			'preset'            => $stored->preset,
			'status'            => $status->value,
			'priority'          => $stored->priority,
			'publishedRevision' => $stored->published_revision,
			'lockVersion'       => $stored->lock_version,
			'owner'             => self::person( $stored->owner ),
			'createdAt'         => self::time( $stored->created_at ),
			'updatedAt'         => self::time( $stored->updated_at ),
			'hasChanges'        => $state->has_changes,
			'damaged'           => array_keys(
				array_filter(
					array(
						'draft'     => $state->is_draft_damaged,
						'published' => $state->is_published_damaged,
					)
				)
			),
			'can'               => array(
				'publish'  => $is_alive && ! $state->is_draft_damaged && ( $state->has_changes || DefinitionStatus::Published !== $status ),
				'pause'    => DefinitionStatus::Published === $status,
				'resume'   => DefinitionStatus::Paused === $status && ! $state->is_published_damaged,
				'trash'    => $is_alive && ! $state->is_published_damaged,
				'restore'  => ! $is_alive,
				'rollback' => $is_alive && $state->revisions > 1,
			),
		);
	}

	/**
	 * A target in words. All parts of it have to be true for a product.
	 *
	 * @param array<int, string> $products Names by ID.
	 * @param array<int, string> $terms    The same for categories and tags.
	 */
	public static function target( stdClass $target, array $products, array $terms ): string {
		$parts = array();

		foreach ( get_object_vars( $target ) as $property => $value ) {
			// The target of an unfinished draft can hold anything.
			$id      = is_int( $value ) ? $value : 0;
			$parts[] = match ( $property ) {
				'all'         => __( 'Whole store', 'casoware-custom-choices' ),
				// The name of a variation begins with the one of its product.
				'productId'   => isset( $target->variationId ) ? null : ( $products[ $id ] ?? self::missing( $id ) ),
				'variationId' => $products[ $id ] ?? self::missing( $id ),
				/* translators: %s: name of a product category. */
				'category'    => sprintf( __( 'Category %s', 'casoware-custom-choices' ), $terms[ $id ] ?? "#$id" ),
				/* translators: %s: name of a product tag. */
				'tag'         => sprintf( __( 'Tag %s', 'casoware-custom-choices' ), $terms[ $id ] ?? "#$id" ),
				'productType' => 'variable' === $value ? __( 'Variable products', 'casoware-custom-choices' ) : __( 'Simple products', 'casoware-custom-choices' ),
				default       => null,
			};
		}

		return implode( ' + ', array_filter( $parts, is_string( ... ) ) );
	}

	/**
	 * @return array{id: int, name: string}
	 */
	private static function person( int $id ): array {
		return array(
			'id'   => $id,
			'name' => self::user( $id ),
		);
	}

	private static function time( DateTimeImmutable $moment ): string {
		return $moment->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}
}
