<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ProductStatus;
use Casoware\CustomChoices\Catalog\ShopNumber;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Storage\StoredDefinition;
use stdClass;

/** What the import would do with one product. */
final readonly class PlannedHost {
	/** Every option has a decision, the prices are the same, and nothing speaks against an approval. */
	public const MAPPED = 'mapped';

	/** Something has to be decided or repaired first. */
	public const BLOCKED = 'blocked';

	/** In the trash or in a status that nobody knows, so it is listed and left alone. */
	public const REPORT_ONLY = 'report_only';

	public int $id;

	/** Binds an approval to everything that the reviewer saw except amounts and quantities of the day. */
	public string $digest;

	/**
	 * @param FoundProduct|null                                 $facts           Of the product in this store. Null when it is not there.
	 * @param string|null                                       $stored_digest   Of the metadata in the store now. Null without any.
	 * @param array<array-key, array<int, Decision>>               $mapping         By field ID and option index.
	 * @param array<int, FoundProduct>                          $parts           Of the decisions, by product or variation.
	 * @param array<string, list<FoundProduct>>                 $candidates      Suggestions by label. Nobody has approved them.
	 * @param stdClass|null                                     $document        For no product. Null while the host is not mapped.
	 * @param StoredDefinition|null                             $definition      In the store, from an earlier import.
	 * @param list<int>                                         $global_ids      Groups for many products that apply to this one.
	 * @param array<string, mixed>                              $shop            Currency and scope, the same for all hosts.
	 * @param self::MAPPED|self::BLOCKED|self::REPORT_ONLY      $state
	 * @param list<Problem>                                     $problems
	 * @param array<int, Family>                                $families        Products with variations of the decisions, by ID.
	 */
	public function __construct(
		public SourceHost $source,
		public ?FoundProduct $facts,
		public ?string $stored_digest,
		public array $mapping,
		public array $parts,
		public array $candidates,
		public ?stdClass $document,
		public ?StoredDefinition $definition,
		public array $global_ids,
		public array $shop,
		public string $state,
		public array $problems,
		public HostPrices $prices,
		public array $families,
	) {
		$this->id     = $source->id;
		$this->digest = Json::hash(
			array(
				'source'   => array( $source->format, $source->digest, $source->excludes_global ),
				'stored'   => $stored_digest,
				'mapping'  => self::plain( $mapping ),
				'host'     => null === $facts ? null : self::identity( $facts ) + array(
					// Publishing it later changes nothing that somebody has approved.
					'status' => self::is_importable( $facts->status ) ? 'publish' : $facts->status,
					'hidden' => $facts->is_hidden,
					'mode'   => $facts->mode->value,
				),
				'parts'    => array_map( self::identity( ... ), array_values( $parts ) ),
				'document' => null === $document ? null : Json::canonical( $document ),
				'globals'  => $global_ids,
				'shop'     => $shop,
			)
		);
	}

	/** An unpublished product is imported like a published one and keeps its status: shoppers see the new options once somebody publishes it. */
	public static function is_importable( string $status ): bool {
		return 'publish' === $status || ProductStatus::is_unpublished( $status );
	}

	/** Published, hidden, unavailable, unpublished or missing: how the shop treats the product now. */
	public function visibility(): string {
		return match ( true ) {
			null === $this->facts                   => 'missing',
			'publish' !== $this->facts->status      => 'unpublished',
			$this->facts->is_hidden                 => 'hidden',
			! $this->is_available()                 => 'unavailable',
			default                                 => 'published',
		};
	}

	/** Whether the shop can sell it now, seen or not. */
	public function is_available(): bool {
		return null !== $this->facts && $this->facts->product->purchasable && StockStatus::OutOfStock !== $this->facts->product->stock_status;
	}

	/**
	 * @return list<Problem>
	 */
	public function blocking(): array {
		return array_values( array_filter( $this->problems, static fn( Problem $problem ): bool => $problem->is_blocking ) );
	}

	public function decision( SourceGroup $group, SourceOption $option ): ?Decision {
		return $this->mapping[ $group->field_id ][ $option->index ] ?? null;
	}

	/** What the option costs now, in minor units. */
	public function old_amount( SourceOption $option ): int {
		return ShopNumber::amount( $option->price, $this->shop['decimals'] ) ?? 0;
	}

	/** What the part costs as this option in the definition, in minor units. Null when the option is not a part. */
	public function new_amount( SourceGroup $group, SourceOption $option ): ?int {
		$decision = $this->decision( $group, $option );

		return match ( true ) {
			Decision::PART !== $decision?->use => null,
			null === $decision->price          => $this->old_amount( $option ),
			default                            => ShopNumber::amount( $decision->price, $this->shop['decimals'] ),
		};
	}

	/** The new amount as decimal text, empty when the option is not a part. */
	public function new_price( SourceGroup $group, SourceOption $option ): string {
		$amount = $this->new_amount( $group, $option );

		return null === $amount ? '' : Money::format( $amount, $this->shop['decimals'] );
	}

	/**
	 * Options whose price the reviewer has changed. A price that is the one of the old option again is no change.
	 *
	 * @return list<array{group: SourceGroup, option: SourceOption, old: int, new: int}>
	 */
	public function price_changes(): array {
		$changes = array();

		foreach ( $this->source->groups as $group ) {
			foreach ( $group->options as $option ) {
				$old = $this->old_amount( $option );
				$new = $this->new_amount( $group, $option );

				if ( null !== $new && $old !== $new ) {
					$changes[] = array(
						'group'  => $group,
						'option' => $option,
						'old'    => $old,
						'new'    => $new,
					);
				}
			}
		}

		return $changes;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$definition = $this->definition;

		return array(
			'id'           => $this->id,
			'state'        => $this->state,
			'digest'       => $this->digest,
			'source'       => array(
				'scope'          => 'local',
				'format'         => $this->source->format,
				'digest'         => $this->source->digest,
				'row'            => $this->source->row,
				'excludesGlobal' => $this->source->excludes_global,
			),
			'host'         => null === $this->facts ? null : self::product( $this->facts ) + array(
				'visibility' => $this->visibility(),
				'available'  => $this->is_available(),
				'hidden'     => $this->facts->is_hidden,
			),
			'definition'   => array(
				'id'          => DocumentBuilder::key( $this->id ),
				'status'      => $definition?->status->value,
				'revision'    => $definition?->published_revision,
				'lockVersion' => $definition?->lock_version,
				'document'    => $this->document,
			),
			'groups'       => array_map( $this->group( ... ), $this->source->groups ),
			'globalGroups' => $this->global_ids,
			'priceOwner'   => array(
				'now'   => StoreReader::GROUPS,
				'after' => array() === $this->global_ids && self::MAPPED === $this->state ? 'casoware-custom-choices' : 'unclear',
			),
			'prices'       => $this->prices->to_array(),
			'issues'       => array_map( static fn( Problem $problem ): array => $problem->to_array(), $this->problems ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function group( SourceGroup $group ): array {
		return array(
			'key'              => $group->key,
			'fieldId'          => $group->field_id,
			'nodeId'           => DocumentBuilder::node_id( $group ),
			'name'             => $group->name,
			'label'            => DocumentBuilder::plain( $group->name ),
			'display'          => $group->display,
			'required'         => $group->is_required,
			'description'      => $group->description,
			'showsDescription' => $group->shows_description,
			'placeholder'      => $group->placeholder,
			'rawDefault'       => $group->raw_default,
			'default'          => $group->default_index,
			'unknown'          => $group->unknown,
			'dropped'          => (object) $group->dropped,
			'options'          => array_map( fn( SourceOption $option ): array => $this->option( $group, $option ), $group->options ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function option( SourceGroup $group, SourceOption $option ): array {
		$decision = $this->decision( $group, $option );
		$part     = $this->parts[ $decision?->part_id() ?? 0 ] ?? null;

		return array(
			'index'      => $option->index,
			'optionId'   => DocumentBuilder::option_id( $group, $option ),
			'rawLabel'   => $option->label,
			'label'      => DocumentBuilder::plain( $option->label ),
			'visible'    => $option->is_visible,
			'price'      => $option->price,
			'priceType'  => $option->price_type,
			'newPrice'   => Decision::PART === $decision?->use ? $this->new_price( $group, $option ) : null,
			'approved'   => $decision?->to_array(),
			'candidates' => null === $decision ? array_map( self::product( ... ), $this->candidates[ $option->label ] ?? array() ) : array(),
			'part'       => null === $part || null === $this->facts ? null : self::product( $part ) + array(
				'taxDiffers' => $part->product->tax_class !== $this->facts->product->tax_class,
				// Until now the option was a text on the line of the host and took nothing from any stock.
				'stockIsNew' => null !== $part->pool,
			),
		) + ( array() === ( $decision->variations ?? array() ) ? array() : array(
			'variations' => array_map( self::product( ... ), array_values( array_intersect_key( $this->parts, array_flip( $decision->variations ) ) ) ),
		) );
	}

	/**
	 * What a reviewer has to know about a product before it becomes a part.
	 *
	 * @return array<string, mixed>
	 */
	private static function product( FoundProduct $found ): array {
		return self::identity( $found ) + array(
			'name'     => $found->name,
			'status'   => $found->status,
			'mode'     => $found->mode->value,
			'stock'    => $found->pool?->quantity,
			// What a shopper pays for it alone, in minor units.
			'ownPrice' => $found->product->alone()->active_price,
			'problems' => array_map( static fn( \BackedEnum $code ): string => (string) $code->value, $found->problems ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function identity( FoundProduct $found ): array {
		$product = $found->product;

		return array(
			'productId'   => $product->id,
			'parentId'    => $product->parent_id,
			'type'        => $product->type->value,
			'sku'         => $found->sku,
			'taxClass'    => $product->tax_class,
			'virtual'     => $product->virtual,
			'stockOwner'  => $product->stock_owner_id,
			'stockStatus' => null === $product->stock_owner_id ? $product->stock_status->value : null,
		);
	}

	/**
	 * @param array<array-key, array<int, Decision>> $mapping
	 */
	public static function plain( array $mapping ): stdClass {
		return (object) array_map( static fn( array $decisions ): stdClass => (object) array_map( static fn( Decision $decision ): array => $decision->to_array(), $decisions ), $mapping );
	}
}
