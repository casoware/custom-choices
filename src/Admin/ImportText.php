<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\HostState;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\Unreadable;

/** What the import says, in words for staff. Whoever prints the texts escapes them. */
final class ImportText {
	public static function problem( Problem $problem ): string {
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
			'document'          => sprintf(
				/* translators: 1: short name of an error. 2: place in a definition. */
				__( 'The definition would not be valid: %1$s at "%2$s".', 'casoware-custom-choices' ),
				$problem->error->value,
				$problem->property
			),
			default             => self::plain( $problem->reason ) ?? self::source( $problem->reason ),
		};

		return $text . self::place( '' === $problem->property || in_array( $problem->property, array( 'options', 'price_type' ), true ) || 'document' === $problem->reason ? '' : $problem->property, $problem->row );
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
			'part_needs_variation'   => __( 'This product has variations. Choose one of them.', 'casoware-custom-choices' ),
			'part_open_attributes'   => __( 'This variation leaves an attribute open. Choose one with a value for every attribute.', 'casoware-custom-choices' ),
			'part_type'              => __( 'Only a simple product or a variation can be a part.', 'casoware-custom-choices' ),
			'price_type'             => __( 'Only amounts for each unit can be imported. This option has another type of price.', 'casoware-custom-choices' ),
			'negative_price'         => __( 'An option with a discount cannot be imported.', 'casoware-custom-choices' ),
			'price_decimals'         => __( 'The amount has more decimals than the currency of the shop.', 'casoware-custom-choices' ),
			'field_type'             => __( 'Only fields with a list of options can be imported.', 'casoware-custom-choices' ),
			'field_display'          => __( 'This way of showing the options is not known.', 'casoware-custom-choices' ),
			'no_options'             => __( 'The dropdown has no options.', 'casoware-custom-choices' ),
			'default_missing'        => __( 'The preselected option does not exist. Nothing will be preselected.', 'casoware-custom-choices' ),
			'default_hidden'         => __( 'The preselected option is hidden. Nothing will be preselected.', 'casoware-custom-choices' ),
			'repeated_field'         => __( 'Two dropdowns of the product have the same ID.', 'casoware-custom-choices' ),
			'several_values'         => __( 'The product has dropdowns stored twice. Nobody can say which ones are used.', 'casoware-custom-choices' ),
			'not_in_store'           => __( 'This store has no product with this ID.', 'casoware-custom-choices' ),
			'product_type'           => __( 'Only simple and variable products can be imported.', 'casoware-custom-choices' ),
			'other_sku'              => __( 'The product with this ID has another SKU in this store than in the file.', 'casoware-custom-choices' ),
			'store_differs'          => __( 'The product has other dropdowns in this store than in the file.', 'casoware-custom-choices' ),
			'global_group'           => __( 'A group for many products applies to this one as well. It would go on charging.', 'casoware-custom-choices' ),
			'scope_unknown'          => __( 'Nobody has said whether there are groups for many products. Such a group could go on charging.', 'casoware-custom-choices' ),
			'scope_contradicted'     => __( 'You said that there are no groups for many products, but this store has some.', 'casoware-custom-choices' ),
			'price_differs'          => __( 'Some prices would change although nobody has decided it. See the comparison below.', 'casoware-custom-choices' ),
			'nothing_to_compare'     => __( 'No price could be compared, because the product cannot be bought in any form.', 'casoware-custom-choices' ),
			'incomplete'             => __( 'There are too many selections to compare every price.', 'casoware-custom-choices' ),
			'not_published'          => __( 'The product is not published. It is only listed.', 'casoware-custom-choices' ),
			'gone'                   => __( 'The product is not in the source any more.', 'casoware-custom-choices' ),
			'changed_since_seen'     => __( 'Something has changed while you were reading. Look at it again.', 'casoware-custom-choices' ),
			'changed_since_approval' => __( 'Something has changed since the approval. Look at it and approve it again.', 'casoware-custom-choices' ),
			'not_approved'           => __( 'This has to be approved first.', 'casoware-custom-choices' ),
			'definition_changed'     => __( 'Somebody has changed the definition in the meantime. Look at it and approve the import again.', 'casoware-custom-choices' ),
			'definition_trashed'     => __( 'The definition is in the trash. Restore it first.', 'casoware-custom-choices' ),
			'draft_changed'          => __( 'Somebody has edited the draft of the definition. Approve the import and store the draft again.', 'casoware-custom-choices' ),
			'not_applied'            => __( 'The draft has to be stored first.', 'casoware-custom-choices' ),
			'switched'               => __( 'The product uses its definition already. Go back to the old dropdowns first.', 'casoware-custom-choices' ),
			'paused'                 => __( 'The definition is paused. Resume it, or go back to the old dropdowns.', 'casoware-custom-choices' ),
			'dropdowns_again'        => __( 'The product has old dropdowns again beside the ones that were put aside. Remove the new ones in the other plugin first.', 'casoware-custom-choices' ),
			'still_served'           => __( 'Another plugin still offers the old dropdowns after they were put aside. Nothing was changed.', 'casoware-custom-choices' ),
			'backup_changed'         => __( 'The old dropdowns that were put aside are not the ones from the switch. Nothing was changed.', 'casoware-custom-choices' ),
			'other_products'         => __( 'The definition is for other products too, which would lose their choices. Take them out of it first.', 'casoware-custom-choices' ),
			'no_transactions'        => __( 'The database of this store cannot make two changes in one step. A switch could stay half done.', 'casoware-custom-choices' ),
			'not_stored'             => __( 'The database did not keep the change.', 'casoware-custom-choices' ),
			default                  => null,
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

	/** Reasons that are about the form of the data. */
	private static function source( string $reason ): string {
		return match ( $reason ) {
			'file_too_long'     => __( 'The file is too large.', 'casoware-custom-choices' ),
			'empty_file'        => __( 'The file is empty.', 'casoware-custom-choices' ),
			'encoding'          => __( 'The text is not UTF-8.', 'casoware-custom-choices' ),
			'missing_column'    => __( 'A column is missing. Export the products with their custom metadata.', 'casoware-custom-choices' ),
			'repeated_column'   => __( 'A column is there twice.', 'casoware-custom-choices' ),
			'too_many_cells'    => __( 'A row has more cells than there are columns.', 'casoware-custom-choices' ),
			'too_many_rows'     => __( 'The file has too many rows.', 'casoware-custom-choices' ),
			'quotes'            => __( 'A quoted cell does not end as it should.', 'casoware-custom-choices' ),
			'bad_product_id'    => __( 'This is not the ID of a product.', 'casoware-custom-choices' ),
			'repeated_product'  => __( 'A product is there twice.', 'casoware-custom-choices' ),
			'no_dropdowns'      => __( 'No product in the file has dropdowns.', 'casoware-custom-choices' ),
			'truncated_id'      => __( 'An ID has lost digits, as happens in a spreadsheet.', 'casoware-custom-choices' ),
			'missing_id'        => __( 'A dropdown has no ID.', 'casoware-custom-choices' ),
			'object'            => __( 'The data has an object in it, which is never read.', 'casoware-custom-choices' ),
			'bad_price'         => __( 'This is not an amount.', 'casoware-custom-choices' ),
			'gap_in_options'    => __( 'Options are missing between others.', 'casoware-custom-choices' ),
			'too_long', 'too_deep', 'too_many_elements' => __( 'The dropdowns are larger than this import reads.', 'casoware-custom-choices' ),
			default             => __( 'The stored dropdowns do not have the expected form.', 'casoware-custom-choices' ),
		};
	}

	private static function place( string $property, ?int $row ): string {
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
	public static function status( HostState $state, ?PlannedHost $plan ): string {
		$status = $state->status();

		return match ( true ) {
			HostState::ACTIVE === $status                                   => __( 'Uses its definition', 'casoware-custom-choices' ),
			HostState::PAUSED === $status                                   => __( 'Definition is paused', 'casoware-custom-choices' ),
			HostState::CONFLICT === $status                                 => __( 'Dropdowns twice', 'casoware-custom-choices' ),
			HostState::UNFINISHED === $status                               => __( 'Switch was interrupted', 'casoware-custom-choices' ),
			null === $plan                                                  => __( 'Not in the source', 'casoware-custom-choices' ),
			PlannedHost::REPORT_ONLY === $plan->state                       => __( 'Not published', 'casoware-custom-choices' ),
			self::has_changed( $state, $plan ), $state->has_edited_draft()  => __( 'Changed since the approval', 'casoware-custom-choices' ),
			PlannedHost::BLOCKED === $plan->state                           => __( 'Needs you', 'casoware-custom-choices' ),
			HostState::APPLIED === $status                                  => __( 'Ready to switch', 'casoware-custom-choices' ),
			HostState::APPROVED === $status                                 => __( 'Approved', 'casoware-custom-choices' ),
			default                                                         => __( 'Ready to approve', 'casoware-custom-choices' ),
		};
	}

	/** Color of the state: `good`, `bad`, `open` or `quiet`. */
	public static function tone( HostState $state, ?PlannedHost $plan ): string {
		return match ( true ) {
			HostState::ACTIVE === $state->status()                                                                          => 'good',
			in_array( $state->status(), array( HostState::PAUSED, HostState::CONFLICT, HostState::UNFINISHED ), true )      => 'bad',
			null === $plan, PlannedHost::REPORT_ONLY === $plan->state                                                       => 'quiet',
			PlannedHost::BLOCKED === $plan->state, self::has_changed( $state, $plan ), $state->has_edited_draft()           => 'open',
			default                                                                                                         => 'quiet',
		};
	}

	public static function has_changed( HostState $state, ?PlannedHost $plan ): bool {
		return null !== $state->record->approval && $state->record->approval['digest'] !== $plan?->digest;
	}

	public static function visibility( PlannedHost $plan ): string {
		return match ( $plan->visibility() ) {
			'missing'     => __( 'Not in this store', 'casoware-custom-choices' ),
			'unpublished' => __( 'Not published', 'casoware-custom-choices' ),
			'hidden'      => __( 'Hidden in the shop', 'casoware-custom-choices' ),
			'unavailable' => __( 'Cannot be bought now', 'casoware-custom-choices' ),
			default       => __( 'Published', 'casoware-custom-choices' ),
		};
	}

	/**
	 * @return array<string, string> By value of ImportPlan::SCOPES.
	 */
	public static function scopes(): array {
		return array(
			ImportPlan::UNKNOWN  => __( 'I do not know yet', 'casoware-custom-choices' ),
			ImportPlan::EMPTY    => __( 'There are none', 'casoware-custom-choices' ),
			ImportPlan::SUPPLIED => __( 'There are some, and I know which products they are for', 'casoware-custom-choices' ),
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
			'applied'                => __( 'Stored the draft', 'casoware-custom-choices' ),
			'activated'              => __( 'Switched to the definition', 'casoware-custom-choices' ),
			'rolled_back'            => __( 'Went back to the old dropdowns', 'casoware-custom-choices' ),
			'activation_interrupted' => __( 'A switch was interrupted and undone', 'casoware-custom-choices' ),
			default                  => __( 'Going back was interrupted and undone', 'casoware-custom-choices' ),
		};
	}
}
