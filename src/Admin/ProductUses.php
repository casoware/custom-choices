<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\ProductUsage;
use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Catalog\UsagePage;
use Casoware\CustomChoices\Catalog\UsedIn;
use Casoware\CustomChoices\Naming;
use Casoware\CustomChoices\Quote\TargetText;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\StorageFailure;
use stdClass;

/** What the definitions in force need of a product, for the warning in its form before anything is saved. */
final readonly class ProductUses {
	/** Definitions of each kind. A warning with more names says no more. */
	private const MOST = 20;

	public function __construct( private ProductUsage $usage ) {}

	/**
	 * Nothing when the tables cannot be read. A product must be editable all the same, and TableNotices says what is wrong.
	 *
	 * @return array{parts: list<array<string, mixed>>, hosts: list<array<string, mixed>>, more: bool} The type `Uses` of the script.
	 */
	public function in_force( int $product_id ): array {
		try {
			return $this->look_up( $product_id );
		} catch ( StorageFailure ) {
			return array(
				'parts' => array(),
				'hosts' => array(),
				'more'  => false,
			);
		}
	}

	/**
	 * @return array{parts: list<array<string, mixed>>, hosts: list<array<string, mixed>>, more: bool}
	 */
	private function look_up( int $product_id ): array {
		$parts = $this->usage->as_component( $product_id, 1, self::MOST, DefinitionStatus::Published );
		$hosts = $this->usage->as_host( $product_id, 1, self::MOST, DefinitionStatus::Published );
		$found = array(
			'parts' => array(),
			'hosts' => array(),
			'more'  => max( $parts->total, $hosts->total ) > self::MOST,
		);

		foreach ( $parts->uses as $use ) {
			$places = array_values( array_filter( $use->places, static fn( array $place ): bool => $place[2] ) );

			if ( array() !== $places ) {
				$found['parts'][] = self::definition( $parts, $use ) + array( 'places' => array_map( static fn( array $place ): array => self::place( $place[0] ), $places ) );
			}
		}

		foreach ( $hosts->uses as $use ) {
			if ( array() !== array_filter( $use->targets, static fn( array $target ): bool => $target[2] ) ) {
				$found['hosts'][] = self::definition( $hosts, $use );
			}
		}

		return $found;
	}

	/**
	 * @return array{title: string, url: string, hosts: list<string>}
	 */
	private static function definition( UsagePage $page, UsedIn $use ): array {
		$stored = $use->item->state->stored;

		return array(
			'title' => Naming::definition( $stored->title, $stored->key ),
			'url'   => current_user_can( LibraryPage::CAPABILITY ) ? admin_url( 'admin.php?page=' . LibraryPage::SLUG . '&definition=' . rawurlencode( $stored->key ) ) : '',
			'hosts' => array_map( static fn( stdClass $target ): string => TargetText::of( $target, $page->products, $page->terms ), $use->hosts ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function place( object $place ): array {
		$mode = null === $place->variation_id ? '' : get_post_meta( $place->variation_id, SalesModes::META, true );

		return array(
			'label'       => '' === $place->option_label ? $place->label : "$place->label › $place->option_label",
			'variationId' => $place->variation_id,
			'link'        => $place->link,
			'mode'        => is_string( $mode ) ? $mode : '?',
			'hasOwnSku'   => null !== $place->variation_id && '' !== (string) get_post_meta( $place->variation_id, '_sku', true ),
		);
	}
}
