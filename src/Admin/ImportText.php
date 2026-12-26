<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\FoundAttribute;
use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ProductStatus;
use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\StoreReader;
use Casoware\CustomChoices\Import\Unreadable;

/** What the import says, in words for staff. Whoever prints the texts escapes them. */
final class ImportText {
	/** What keeps a product from being a part, all of which somebody can repair. */
	private const PART_PROBLEMS = array( IssueCode::ProductUnavailable, IssueCode::NotAComponent, IssueCode::MissingPrice, IssueCode::MissingSku, IssueCode::RequiredChoices );

	/** Variations that a text names. The others are counted. */
	private const MOST_NAMES = 5;

	public static function problem( Problem $problem ): string {
		if ( self::is_of_host( $problem ) ) {
			return self::host( $problem->error, array( (int) $problem->number ) );
		}

		if ( null !== $problem->number && ( in_array( $problem->reason, array( 'part_not_ready', 'part_missing' ), true ) || ( 'product_not_ready' === $problem->reason && in_array( $problem->error, self::PART_PROBLEMS, true ) ) ) ) {
			return self::part( 'part_missing' === $problem->reason ? IssueCode::ProductUnavailable : $problem->error, $problem->number );
		}

		$text = match ( $problem->reason ) {
			'part_not_ready'    => sprintf(
				/* translators: %s: reason, such as "it has no price." */
				__( 'The chosen product does not fit yet: %s', 'casoware-custom-choices' ),
				ProductNotices::reason( $problem->error )
			),
			'product_not_ready' => sprintf(
				/* translators: 1: ID of a product. 2: reason, such as "it has no price." */
				__( 'Product #%1$d does not fit: %2$s', 'casoware-custom-choices' ),
				$problem->number ?? 0,
				ProductNotices::reason( $problem->error )
			),
			'open_carts'        => sprintf(
				/* translators: %d: number of carts. */
				_n( '%d open cart has this product. Confirm that you know about it.', '%d open carts have this product. Confirm that you know about them.', $problem->number ?? 0, 'casoware-custom-choices' ),
				$problem->number ?? 0
			),
			'open_value_taken'  => sprintf(
				/* translators: 1: values of attributes, such as "Blue, Red". 2: name of another variation. */
				__( 'Customers cannot choose %1$s with this option, although the list shows it: the shop has a variation of its own for it, %2$s. To offer that one as well, enter the product itself in place of one variation.', 'casoware-custom-choices' ),
				$problem->property,
				self::product( (int) $problem->number )
			),
			default             => self::plain( $problem->reason ) ?? self::source( $problem->reason ),
		};

		return $text . self::place( 'malformed_source' === $problem->error->value || null !== $problem->row ? $problem->property : '', $problem->row );
	}

	public static function unreadable( Unreadable $error ): string {
		return self::source( $error->reason ) . self::place( $error->property, $error->row );
	}

	/** Reasons that are about a product or a decision. */
	private static function plain( string $reason ): ?string {
		return match ( $reason ) {
			'paid_without_part'      => __( 'It costs something, so it needs a product with a SKU.', 'casoware-custom-choices' ),
			'undecided'              => __( 'Say what this option is.', 'casoware-custom-choices' ),
			'part_missing'           => __( 'There is no product with this SKU or ID.', 'casoware-custom-choices' ),
			'repeated_sku'           => __( 'Several products have this SKU. Enter the ID of one, such as #123.', 'casoware-custom-choices' ),
			'part_is_host'           => __( 'A product cannot be a part of itself.', 'casoware-custom-choices' ),
			'part_needs_variation'   => __( 'This product has variations. Tick those that the shopper can choose, and save the decisions.', 'casoware-custom-choices' ),
			'part_type'              => __( 'Only a simple product or a variation can be a part.', 'casoware-custom-choices' ),
			'price_type'             => __( 'Only amounts for each unit can be imported. This option has another type of price.', 'casoware-custom-choices' ),
			'negative_price'         => __( 'An option with a discount cannot be imported.', 'casoware-custom-choices' ),
			'price_decimals'         => __( 'The amount has more decimals than the currency of the shop.', 'casoware-custom-choices' ),
			'field_type'             => __( 'Only fields with a list of options can be imported, and this is another one. Remove it in the old plugin, or leave this product as it is.', 'casoware-custom-choices' ),
			'field_display'          => __( 'This way of showing the options is not known. Choose a dropdown, radio buttons or images in the old plugin.', 'casoware-custom-choices' ),
			'no_visible_options'     => __( 'Customers have to choose here, but every option is hidden, so nobody could buy the product. In the old plugin, show an option, or do not require this dropdown.', 'casoware-custom-choices' ),
			'too_many_dropdowns'     => __( 'The product has more dropdowns than can be imported. Remove some in the old plugin.', 'casoware-custom-choices' ),
			'amount_too_large'       => __( 'The amount is too large. Correct it in the old plugin.', 'casoware-custom-choices' ),
			'empty_name'             => __( 'A dropdown has no name, so customers do not see what they choose. Give it one in the old plugin.', 'casoware-custom-choices' ),
			'empty_label'            => __( 'This option has no text, so customers see an empty line. Give it one in the old plugin.', 'casoware-custom-choices' ),
			'other_definition'       => __( 'This product has other options in Custom Choices already, which are damaged or do not fit together with the new ones. Open Custom Choices, and correct those or take the product out of them.', 'casoware-custom-choices' ),
			Problem::FAULT           => __( 'This is a fault in this plugin, not in your product: it cannot make the new options from these dropdowns. Your decisions are kept, and the shop has not changed. The log of WooCommerce has the technical detail for whoever looks after the plugin.', 'casoware-custom-choices' ),
			'no_options'             => __( 'The dropdown has no options. Remove it in the old plugin, or give it some.', 'casoware-custom-choices' ),
			'default_missing'        => __( 'The preselected option does not exist. Nothing will be preselected.', 'casoware-custom-choices' ),
			'default_hidden'         => __( 'The preselected option is hidden. Nothing will be preselected.', 'casoware-custom-choices' ),
			'repeated_field'         => __( 'Two dropdowns of the product have the same ID. In the old plugin, remove one of them and make it anew.', 'casoware-custom-choices' ),
			'several_values'         => __( 'The product has dropdowns stored twice. Nobody can say which ones are used.', 'casoware-custom-choices' ),
			'not_in_store'           => __( 'This store has no product with this ID.', 'casoware-custom-choices' ),
			'product_type'           => __( 'Only simple and variable products can be imported.', 'casoware-custom-choices' ),
			'other_sku'              => __( 'The product with this ID has another SKU in this store than in the file.', 'casoware-custom-choices' ),
			'store_differs'          => __( 'The product has other dropdowns in this store than in the file.', 'casoware-custom-choices' ),
			'global_group'           => __( 'A global add-on of the old plugin applies to this product as well, and would go on charging. Exclude the product from it there.', 'casoware-custom-choices' ),
			'scope_unknown'          => __( 'Nobody has said yet whether there are global add-ons. One could go on charging beside the new options. Answer the question above the list of products.', 'casoware-custom-choices' ),
			'scope_contradicted'     => __( 'You said that there are no global add-ons, but this store has some. Answer the question above the list of products again.', 'casoware-custom-choices' ),
			'price_unknown'          => __( 'Some prices cannot be calculated yet.', 'casoware-custom-choices' ),
			'price_differs'          => __( 'Some prices would change although nobody has decided it. See the comparison below.', 'casoware-custom-choices' ),
			'nothing_to_compare'     => __( 'No price could be compared, because the product cannot be bought in any form.', 'casoware-custom-choices' ),
			'incomplete'             => __( 'There are too many selections to compare every price.', 'casoware-custom-choices' ),
			'left_alone'             => __( 'It is in the trash, or has a status that WordPress itself does not have. Its old dropdowns stay, and nothing changes. To import it, restore it first.', 'casoware-custom-choices' ),
			'gone'                   => __( 'The product is not in the source any more.', 'casoware-custom-choices' ),
			'changed_since_seen'     => __( 'Something has changed while you were reading. Look at it again.', 'casoware-custom-choices' ),
			'changed_since_approval' => __( 'Something has changed since the approval. Look at it and approve it again.', 'casoware-custom-choices' ),
			'not_approved'           => __( 'This has to be approved first.', 'casoware-custom-choices' ),
			'definition_changed'     => __( 'Somebody has changed the new options in the meantime. Look at them, then approve again.', 'casoware-custom-choices' ),
			'definition_trashed'     => __( 'The new options are in the trash of Custom Choices. Restore them first.', 'casoware-custom-choices' ),
			'draft_changed'          => __( 'Somebody has edited the new options since they were prepared. Approve and prepare them again, which replaces those changes.', 'casoware-custom-choices' ),
			'not_applied'            => __( 'The new options have to be prepared first.', 'casoware-custom-choices' ),
			'switched'               => __( 'The product is live already. Go back to the old dropdowns first.', 'casoware-custom-choices' ),
			'paused'                 => __( 'The new options are paused, so shoppers see none. Open them in the editor and resume them, or go back to the old dropdowns.', 'casoware-custom-choices' ),
			'dropdowns_again'        => __( 'The product has old dropdowns again beside the ones that were put aside. Remove the new ones in the old plugin first.', 'casoware-custom-choices' ),
			'still_served'           => __( 'Another plugin still offers the old dropdowns after they were put aside. Nothing was changed.', 'casoware-custom-choices' ),
			'backup_changed'         => __( 'The old dropdowns that were put aside are not the ones from the day when the product went live. Nothing was changed.', 'casoware-custom-choices' ),
			'other_products'         => __( 'The new options are for other products too, which would lose their choices. Open them in the editor and take the other products out first.', 'casoware-custom-choices' ),
			'no_transactions'        => __( 'The database of this store cannot make two changes in one step. Going live could stay half done.', 'casoware-custom-choices' ),
			'not_stored'             => __( 'The database did not keep the change.', 'casoware-custom-choices' ),
			default                  => null,
		};
	}

	/**
	 * Problems in words. Variations of the main product that lack the same are in one line.
	 *
	 * @param list<Problem> $problems
	 * @return list<array{string, Problem}> The text, and the first problem that it is about.
	 */
	public static function lines( array $problems ): array {
		$groups = array();

		foreach ( $problems as $at => $problem ) {
			$groups[ self::is_of_host( $problem ) ? $problem->error->value . ( self::has_sku( (int) $problem->number ) ? ' sku' : '' ) : $at ][] = $problem;
		}

		return array_values( array_map( static fn( array $group ): array => array( 1 === count( $group ) ? self::problem( $group[0] ) : self::host( $group[0]->error, array_map( static fn( Problem $problem ): int => (int) $problem->number, $group ) ), $group[0] ), $groups ) );
	}

	/** Whether the switch refuses because of the main product itself or one of its variations, not because of a part. */
	private static function is_of_host( Problem $problem ): bool {
		return 'product_not_ready' === $problem->reason && null !== $problem->number && in_array( (int) $problem->path, array( $problem->number, (int) wp_get_post_parent_id( $problem->number ) ), true );
	}

	/** Its own, or the one of its variable product. */
	private static function has_sku( int $id ): bool {
		return '' !== (string) wc_get_product( $id )?->get_sku();
	}

	/**
	 * What keeps the main product from being sold with the options, and the way out.
	 *
	 * @param non-empty-list<int> $ids The product, or variations of it.
	 */
	private static function host( IssueCode $error, array $ids ): string {
		$count = count( $ids );
		$more  = $count - self::MOST_NAMES;
		$names = implode( ', ', array_map( self::product( ... ), array_slice( $ids, 0, self::MOST_NAMES ) ) );

		if ( $more > 0 ) {
			/* translators: 1: names of variations. 2: number of further ones. */
			$names = sprintf( _n( '%1$s and %2$d more', '%1$s and %2$d more', $more, 'casoware-custom-choices' ), $names, $more );
		}

		return match ( $error ) {
			IssueCode::ProductUnavailable => implode( ' ', array_map( static fn( int $id ): string => self::unavailable( $id, true ), $ids ) ),
			IssueCode::MissingSku         => sprintf(
				self::has_sku( $ids[0] )
					/* translators: %s: names of products. */
					? _n( 'Another product has the same SKU as %s. Give each its own.', 'Other products have the same SKUs as %s. Give each its own.', $count, 'casoware-custom-choices' )
					/* translators: %s: names of products. */
					: _n( '%s has no SKU. Enter one.', '%s have no SKU. Enter one at each, or one at the product, which then counts for all of them.', $count, 'casoware-custom-choices' ),
				$names
			),
			/* translators: %s: names of products. */
			IssueCode::MissingPrice       => sprintf( _n( '%s has no price. Enter one.', '%s have no price. Enter one at each.', $count, 'casoware-custom-choices' ), $names ),
			/* translators: %s: names of products. */
			IssueCode::ComponentOnly, IssueCode::NotForSale => sprintf( _n( '%s is not sold on its own, so nobody could choose its options. Change its sales channels.', '%s are not sold on their own, so nobody could choose their options. Change their sales channels.', $count, 'casoware-custom-choices' ), $names ),
			/* translators: %s: names of products. */
			IssueCode::RequiredChoices, IssueCode::ComponentOnlyDetach => sprintf( __( 'Other options in Custom Choices offer %s as a part, and a part cannot have required choices of its own. Take it out there first.', 'casoware-custom-choices' ), $names ),
			/* translators: %s: names of products. */
			default                       => sprintf( __( 'Other options in Custom Choices for %s are damaged or contradict the new ones. Correct them first.', 'casoware-custom-choices' ), $names ),
		};
	}

	/** What is wrong with a product that is to be a part, and the way out. */
	private static function part( IssueCode $error, int $id ): string {
		$name = self::product( $id );

		return match ( $error ) {
			IssueCode::ProductUnavailable => self::unavailable( $id ),
			IssueCode::NotAComponent      => sprintf(
				/* translators: %s: name of a product. */
				'product_variation' === get_post_type( $id ) ? __( '%s is not approved as a part of other products. Set the sales channels of its variable product, and of the variation if it has its own, to "Component only" or "Both".', 'casoware-custom-choices' ) : __( '%s is not approved as a part of other products. Set its sales channels to "Component only" or "Both".', 'casoware-custom-choices' ),
				$name
			),
			/* translators: %s: name of a product. */
			IssueCode::MissingPrice       => sprintf( __( '%s has no price. Enter one.', 'casoware-custom-choices' ), $name ),
			IssueCode::MissingSku         => sprintf(
				/* translators: %s: name of a product. */
				self::has_sku( $id ) ? __( 'Another product has the same SKU as %s. Give each its own.', 'casoware-custom-choices' ) : __( '%s has no SKU. Enter one.', 'casoware-custom-choices' ),
				$name
			),
			/* translators: %s: name of a product. */
			IssueCode::RequiredChoices    => sprintf( __( '%s has required choices of its own, so it cannot be a part. Choose another product.', 'casoware-custom-choices' ), $name ),
			/* translators: %s: name of a variation. */
			default                       => sprintf( __( 'The shop does not find %s by its attributes, for example because another variation has the same ones. Correct the variations.', 'casoware-custom-choices' ), $name ),
		};
	}

	/**
	 * Why nobody can buy a product, and the way out.
	 *
	 * @param bool $is_host Whether it is the main product, or a variation of it. That one need not be published.
	 */
	private static function unavailable( int $id, bool $is_host = false ): string {
		$name      = self::product( $id );
		$parent_id = 'product_variation' === get_post_type( $id ) ? (int) wp_get_post_parent_id( $id ) : 0;
		$texts     = array();

		if ( 0 === $parent_id ) {
			$texts[] = $is_host && self::is_unpublished( $id ) ? null : self::standing( $id );
		} else {
			$own    = (string) get_post_status( $id );
			$family = $is_host && self::is_unpublished( $parent_id ) ? null : self::standing( $parent_id );

			if ( 'publish' !== $own ) {
				/* translators: %s: name of a variation. */
				$texts[] = 'trash' === $own ? self::standing( $id ) : sprintf( __( 'The variation %s is switched off. Tick "Enabled" at it.', 'casoware-custom-choices' ), $name );
			}

			if ( null !== $family ) {
				/* translators: 1: name of a variation. 2: name of its variable product. */
				$texts[] = sprintf( __( '%1$s is a variation of %2$s.', 'casoware-custom-choices' ), $name, self::product( $parent_id ) ) . ' ' . $family;
			}
		}

		$texts = array_filter( $texts );

		/* translators: %s: name of a product. */
		return array() === $texts ? sprintf( __( 'The shop does not sell %s: another plugin closes it, or it has no variation that can be bought.', 'casoware-custom-choices' ), $name ) : implode( ' ', $texts );
	}

	/** Whether shoppers see a product only after somebody publishes it. */
	public static function is_unpublished( int $id ): bool {
		return ProductStatus::is_unpublished( get_post_status( $id ) );
	}

	/** What the status of a product says about buying it. Null when it is published. */
	private static function standing( int $id ): ?string {
		$name = self::product( $id );

		return match ( get_post_status( $id ) ) {
			'publish' => null,
			/* translators: %s: ID of a product, such as #123. */
			false     => sprintf( __( 'The product %s is deleted. Choose another one.', 'casoware-custom-choices' ), $name ),
			/* translators: %s: name of a product. */
			'trash'   => sprintf( __( '%s is in the trash. Restore it, or choose another product.', 'casoware-custom-choices' ), $name ),
			/* translators: %s: name of a product. */
			'draft', 'auto-draft' => sprintf( __( '%s is still a draft. The option waits until you publish it.', 'casoware-custom-choices' ), $name ),
			/* translators: %s: name of a product. */
			'pending' => sprintf( __( '%s is waiting for review. Publish it.', 'casoware-custom-choices' ), $name ),
			/* translators: %s: name of a product. */
			'private' => sprintf( __( '%s is private, so customers cannot buy it. Publish it.', 'casoware-custom-choices' ), $name ),
			/* translators: 1: name of a product. 2: date and time. */
			'future'  => sprintf( __( '%1$s is scheduled for %2$s. Publish it now, or go live after that.', 'casoware-custom-choices' ), $name, (string) get_the_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $id ) ),
			/* translators: %s: name of a product. */
			default   => sprintf( __( '%s is not published. Publish it.', 'casoware-custom-choices' ), $name ),
		};
	}

	/** Name of a product or variation, or its ID when it has none. */
	private static function product( int $id ): string {
		$name = html_entity_decode( (string) get_post_field( 'post_title', $id, 'raw' ), ENT_QUOTES, 'UTF-8' );

		return '' === $name ? "#$id" : $name;
	}

	/** What the shop does with the stock of a part from now on. */
	public static function stock( FoundProduct $part ): string {
		if ( null === $part->pool ) {
			return StockStatus::OutOfStock === $part->product->stock_status
				/* translators: %s: name of a product. */
				? sprintf( __( 'WooCommerce does not count the stock of %s, but it is marked as out of stock. Nobody can choose this option until you change that.', 'casoware-custom-choices' ), $part->name )
				/* translators: %s: name of a product. */
				: sprintf( __( 'WooCommerce does not count the stock of %s, so this option never runs out.', 'casoware-custom-choices' ), $part->name );
		}

		$name = $part->pool->owner_id === $part->product->id ? $part->name : self::product( $part->pool->owner_id );

		return sprintf(
			Backorders::No === $part->pool->backorders
				/* translators: 1: name of a product. 2: units in stock. */
				? __( 'Every sale of this option takes one from the stock of %1$s, which is %2$d now. At 0 nobody can choose it. The old option took nothing.', 'casoware-custom-choices' )
				/* translators: 1: name of a product. 2: units in stock. */
				: __( 'Every sale of this option takes one from the stock of %1$s, which is %2$d now. It can be ordered below 0 as well. The old option took nothing.', 'casoware-custom-choices' ),
			$name,
			$part->pool->quantity
		);
	}

	/** What a setting of the old plugin did that the definition does not do. */
	public static function dropped( string $name, string $value ): string {
		return match ( $name ) {
			'title_format'       => 'hide' === $value ? __( 'The name of the dropdown was not shown. From now on it is.', 'casoware-custom-choices' ) : __( 'The name of the dropdown was shown as a heading. From now on it is an ordinary label.', 'casoware-custom-choices' ),
			/* translators: %s: number. */
			'min'                => sprintf( __( 'A lower limit of %s. A list of options has nothing that it could limit.', 'casoware-custom-choices' ), $value ),
			/* translators: %s: number. */
			'max'                => sprintf( __( 'An upper limit of %s. A list of options has nothing that it could limit.', 'casoware-custom-choices' ), $value ),
			/* translators: %s: name of a rule. */
			'restrictions_type'  => sprintf( __( 'A rule for typed text, "%s". A list of options has no typed text.', 'casoware-custom-choices' ), $value ),
			/* translators: %s: text in an empty field. */
			'placeholder_enable' => sprintf( __( 'The text "%s" for a dropdown without a choice was switched off. From now on it is shown.', 'casoware-custom-choices' ), $value ),
			/* translators: 1: name of a setting. 2: its value. */
			default              => sprintf( __( 'The setting "%1$s" with the value "%2$s". This import does not know what it does.', 'casoware-custom-choices' ), $name, mb_strimwidth( $value, 0, 200, '…' ) ),
		};
	}

	/** Why the text in the field of a price cannot be used. */
	public static function bad_price(): string {
		return sprintf(
			/* translators: %s: amount as the shop writes it, such as 4.50. */
			__( 'Enter the price as an amount such as %s, not below zero and without a separator for thousands.', 'casoware-custom-choices' ),
			self::amount( 450 )
		);
	}

	/** An amount in minor units as somebody types it in this shop. */
	public static function amount( int $minor ): string {
		return wc_format_localized_price( Money::format( $minor, wc_get_price_decimals() ) );
	}

	/** What a product costs when it is bought alone. */
	public static function own_price( ?int $minor ): string {
		return null === $minor
			? __( 'No price of its own', 'casoware-custom-choices' )
			/* translators: %s: price. */
			: sprintf( __( '%s on its own', 'casoware-custom-choices' ), ImportForm::money( $minor ) );
	}

	/** The stock of a variation in a few words. */
	public static function units( FoundProduct $part ): string {
		return match ( true ) {
			null === $part->pool                                     => StockStatus::OutOfStock === $part->product->stock_status ? __( 'out of stock', 'casoware-custom-choices' ) : __( 'stock not counted', 'casoware-custom-choices' ),
			/* translators: %d: units in stock. */
			$part->pool->owner_id === $part->product->id             => sprintf( _n( '%d in stock', '%d in stock', $part->pool->quantity, 'casoware-custom-choices' ), $part->pool->quantity ),
			/* translators: %d: units in stock. */
			default                                                  => sprintf( __( '%d in stock for all variations together', 'casoware-custom-choices' ), $part->pool->quantity ),
		};
	}

	/** What the shopper chooses about a part. */
	public static function open( FoundAttribute $attribute ): string {
		$more   = count( $attribute->values ) - self::MOST_NAMES;
		$values = implode( ', ', array_slice( $attribute->values, 0, self::MOST_NAMES ) );

		/* translators: 1: name of an attribute, such as Color. 2: its values. */
		return sprintf( __( 'The shopper chooses %1$s: %2$s', 'casoware-custom-choices' ), $attribute->name, $more > 0 ? sprintf( /* translators: 1: values. 2: number of further ones. */ _n( '%1$s and %2$d more', '%1$s and %2$d more', $more, 'casoware-custom-choices' ), $values, $more ) : $values );
	}

	/** Reasons that are about the form of the data. */
	private static function source( string $reason ): string {
		return match ( $reason ) {
			'file_too_long'     => __( 'The file is too large.', 'casoware-custom-choices' ),
			'empty_file'        => __( 'The file is empty.', 'casoware-custom-choices' ),
			'encoding'          => __( 'The text has characters that cannot be read (it is not UTF-8). Save or export it again.', 'casoware-custom-choices' ),
			'missing_column'    => __( 'A column is missing. Export the products with their custom metadata.', 'casoware-custom-choices' ),
			'repeated_column'   => __( 'A column is there twice.', 'casoware-custom-choices' ),
			'too_many_cells'    => __( 'A row has more cells than there are columns.', 'casoware-custom-choices' ),
			'too_many_rows'     => __( 'The file has too many rows.', 'casoware-custom-choices' ),
			'quotes'            => __( 'A quoted cell does not end as it should.', 'casoware-custom-choices' ),
			'bad_product_id'    => __( 'This is not the ID of a product.', 'casoware-custom-choices' ),
			'repeated_product'  => __( 'A product is there twice.', 'casoware-custom-choices' ),
			'no_dropdowns'      => __( 'No product in the file has dropdowns.', 'casoware-custom-choices' ),
			'truncated_id'      => __( 'An ID has lost digits, as happens in a spreadsheet. Export the products again, and do not open the file before the import.', 'casoware-custom-choices' ),
			'missing_id'        => __( 'A dropdown has no ID. Save the dropdowns again in the old plugin.', 'casoware-custom-choices' ),
			'object'            => __( 'The stored dropdowns contain program data, which is never read for safety. Save them again in the old plugin.', 'casoware-custom-choices' ),
			'bad_price'         => __( 'The price of an option is not an amount. Correct it in the old plugin.', 'casoware-custom-choices' ),
			'gap_in_options'    => __( 'Options are missing between others. Save the dropdowns again in the old plugin.', 'casoware-custom-choices' ),
			'too_long', 'too_deep', 'too_many_elements' => __( 'The dropdowns are larger than this import reads.', 'casoware-custom-choices' ),
			default             => __( 'The stored dropdowns do not have the expected form. Save them again in the old plugin.', 'casoware-custom-choices' ),
		};
	}

	/**
	 * Where something is, for whoever has the file or the dropdowns in front of them.
	 *
	 * @param string $property Name of a column, or a place in the dropdowns such as `[0].options[1].price`, which in a file
	 *                         comes after the name of their metadata.
	 */
	private static function place( string $property, ?int $row ): string {
		if ( 1 === preg_match( '/^([^\[]*)\[([0-9]+)\](?:\.options\[([0-9]+)\])?/', $property, $found ) ) {
			$words = array(
				'' === $found[1] ? '' : "Meta: $found[1]",
				/* translators: %d: position of a dropdown of a product. */
				sprintf( __( 'dropdown %d', 'casoware-custom-choices' ), (int) $found[2] + 1 ),
				/* translators: %d: position of an option in its dropdown. */
				isset( $found[3] ) ? sprintf( __( 'option %d', 'casoware-custom-choices' ), (int) $found[3] + 1 ) : '',
			);

			$property = implode( ', ', array_filter( $words ) );
		} elseif ( null === $row ) {
			$property = '';
		} elseif ( StoreReader::GROUPS === $property ) {
			$property = "Meta: $property";
		}

		return match ( true ) {
			/* translators: 1: number of a row. 2: name of a column or property. */
			null !== $row && '' !== $property => ' ' . sprintf( __( '(row %1$d, %2$s)', 'casoware-custom-choices' ), $row, $property ),
			/* translators: %d: number of a row. */
			null !== $row                     => ' ' . sprintf( __( '(row %d)', 'casoware-custom-choices' ), $row ),
			'' !== $property                  => " ($property)",
			default                           => '',
		};
	}

	/** Where a product stands. */
	public static function status( ImportSteps $steps, int $id ): string {
		return match ( $steps->status ) {
			ImportSteps::FRESH       => __( 'Not started', 'casoware-custom-choices' ),
			/* translators: %d: number of options. */
			ImportSteps::DECIDING    => sprintf( _n( 'Deciding: %d option left', 'Deciding: %d options left', $steps->open, 'casoware-custom-choices' ), $steps->open ),
			ImportSteps::MISSING     => __( 'Something is missing', 'casoware-custom-choices' ),
			ImportSteps::READY       => __( 'Ready to approve', 'casoware-custom-choices' ),
			ImportSteps::APPROVED    => __( 'Approved, not prepared', 'casoware-custom-choices' ),
			ImportSteps::PREPARED    => __( 'Prepared, not live', 'casoware-custom-choices' ),
			ImportSteps::CHANGED     => __( 'Changed since the approval', 'casoware-custom-choices' ),
			ImportSteps::LIVE        => __( 'Live', 'casoware-custom-choices' ),
			ImportSteps::PAUSED      => __( 'The new options are paused', 'casoware-custom-choices' ),
			ImportSteps::TWICE       => __( 'Dropdowns twice', 'casoware-custom-choices' ),
			ImportSteps::INTERRUPTED => __( 'Was interrupted', 'casoware-custom-choices' ),
			/* translators: %s: why, such as "private". */
			ImportSteps::LEFT_OUT    => sprintf( __( 'Left out: %s', 'casoware-custom-choices' ), self::left_out( $id ) ),
			default                  => __( 'No dropdowns any more', 'casoware-custom-choices' ),
		};
	}

	/** How many products stand somewhere, for the line above the list. */
	public static function count( string $status, int $count ): string {
		$text = match ( $status ) {
			/* translators: %d: number of products. */
			ImportSteps::LIVE     => _n( '%d live', '%d live', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::PREPARED => _n( '%d prepared', '%d prepared', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::APPROVED => _n( '%d approved', '%d approved', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::READY    => _n( '%d ready to approve', '%d ready to approve', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::CHANGED  => _n( '%d changed since the approval', '%d changed since the approval', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::DECIDING => _n( '%d started', '%d started', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::FRESH    => _n( '%d not started', '%d not started', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			ImportSteps::LEFT_OUT => _n( '%d left out', '%d left out', $count, 'casoware-custom-choices' ),
			/* translators: %d: number of products. */
			default               => _n( '%d where something is missing', '%d where something is missing', $count, 'casoware-custom-choices' ),
		};

		return sprintf( $text, $count );
	}

	/** Why a product is left out, in a word. */
	public static function left_out( int $id ): string {
		return match ( get_post_status( $id ) ) {
			'trash' => __( 'in the trash', 'casoware-custom-choices' ),
			false   => __( 'not in this store', 'casoware-custom-choices' ),
			default => __( 'cannot be imported', 'casoware-custom-choices' ),
		};
	}

	/** Color of the state: `good`, `bad`, `open` or `quiet`. */
	public static function tone( ImportSteps $steps ): string {
		return match ( $steps->status ) {
			ImportSteps::LIVE                                                      => 'good',
			ImportSteps::PAUSED, ImportSteps::TWICE, ImportSteps::INTERRUPTED      => 'bad',
			ImportSteps::DECIDING, ImportSteps::MISSING, ImportSteps::CHANGED      => 'open',
			default                                                                => 'quiet',
		};
	}

	/**
	 * The five steps, in their order.
	 *
	 * @return list<string>
	 */
	public static function steps(): array {
		return array(
			_x( 'Decide', 'step of the import', 'casoware-custom-choices' ),
			_x( 'Check prices', 'step of the import', 'casoware-custom-choices' ),
			_x( 'Approve', 'step of the import', 'casoware-custom-choices' ),
			_x( 'Prepare', 'step of the import', 'casoware-custom-choices' ),
			_x( 'Go live', 'step of the import', 'casoware-custom-choices' ),
		);
	}

	public static function visibility( PlannedHost $plan ): string {
		return match ( 'unpublished' === $plan->visibility() ? $plan->facts?->status : $plan->visibility() ) {
			'missing'     => __( 'Not in this store', 'casoware-custom-choices' ),
			'draft'       => __( 'Draft', 'casoware-custom-choices' ),
			'pending'     => __( 'Waiting for review', 'casoware-custom-choices' ),
			'private'     => __( 'Private', 'casoware-custom-choices' ),
			'future'      => __( 'Scheduled', 'casoware-custom-choices' ),
			'trash'       => __( 'In the trash', 'casoware-custom-choices' ),
			'hidden'      => __( 'Hidden in the shop', 'casoware-custom-choices' ),
			'unavailable' => __( 'Cannot be bought now', 'casoware-custom-choices' ),
			'published'   => __( 'Published', 'casoware-custom-choices' ),
			default       => __( 'Not published', 'casoware-custom-choices' ),
		};
	}

	/**
	 * What somebody can say about the global add-ons, by value of ImportPlan::SCOPES. It depends on whether there are any.
	 *
	 * @return array<string, string>
	 */
	public static function scopes( bool $has_some ): array {
		return array(
			$has_some ? ImportPlan::SUPPLIED : ImportPlan::EMPTY => $has_some ? __( 'I have seen them', 'casoware-custom-choices' ) : __( 'Right, there are none', 'casoware-custom-choices' ),
			ImportPlan::UNKNOWN => __( 'I have to check first', 'casoware-custom-choices' ),
		);
	}

	/**
	 * @return array<string, string> By use of a Decision.
	 */
	public static function uses(): array {
		return array(
			Decision::ANSWER => __( 'Only an answer', 'casoware-custom-choices' ),
			Decision::BASE   => __( 'Comes with the product', 'casoware-custom-choices' ),
			Decision::PART   => __( 'A product with its own SKU', 'casoware-custom-choices' ),
		);
	}

	/**
	 * @return array<string, string> By fulfillment of a Decision, in the words of the editor.
	 */
	public static function fulfillments(): array {
		return array(
			'loose'     => __( 'Supplied separately', 'casoware-custom-choices' ),
			'installed' => __( 'Installed in the product', 'casoware-custom-choices' ),
			'virtual'   => __( 'Service, nothing to ship', 'casoware-custom-choices' ),
		);
	}

	public static function event( string $event ): string {
		return match ( $event ) {
			'decided'                => __( 'Decided about the options', 'casoware-custom-choices' ),
			'approved'               => __( 'Approved', 'casoware-custom-choices' ),
			'applied'                => __( 'Prepared the new options', 'casoware-custom-choices' ),
			'activated'              => __( 'Went live', 'casoware-custom-choices' ),
			'rolled_back'            => __( 'Went back to the old dropdowns', 'casoware-custom-choices' ),
			'activation_interrupted' => __( 'Going live was interrupted and undone', 'casoware-custom-choices' ),
			default                  => __( 'Going back was interrupted and undone', 'casoware-custom-choices' ),
		};
	}
}
