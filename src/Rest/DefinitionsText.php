<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

/**
 * Says to the author of a definition what is wrong with it, or why an operation is not carried out. Shoppers get other
 * words, see Quote\IssueText. Whoever prints the text escapes it.
 */
final class DefinitionsText {
	/**
	 * @param string $code Of an issue.
	 * @param string $path Of the same, where its place says more than the code.
	 */
	public static function issue( string $code, string $path = '' ): string {
		if ( str_ends_with( $path, '/relativeTo' ) ) {
			return match ( $code ) {
				'unknown_option' => __( 'The option that the amounts are relative to does not exist any more. Choose another one, or the price of the product.', 'casoware-custom-choices' ),
				'hidden_option'  => __( 'The option that the amounts are relative to is not offered any more. Choose another one, or the price of the product.', 'casoware-custom-choices' ),
				default          => __( 'Amounts can be relative to an option only where the shopper chooses one option, the products are shown as a choice, and none of them has a price once per purchase.', 'casoware-custom-choices' ),
			};
		}

		return match ( $code ) {
			'malformed_input'         => __( 'This entry is missing or has the wrong form.', 'casoware-custom-choices' ),
			'unexpected_property'     => __( 'There is something here that a definition cannot have.', 'casoware-custom-choices' ),
			'unknown_node'            => __( 'The selection names a field that does not exist.', 'casoware-custom-choices' ),
			'unknown_option'          => __( 'The selection names an option that does not exist.', 'casoware-custom-choices' ),
			'duplicate_path'          => __( 'The same place is answered twice.', 'casoware-custom-choices' ),
			'limit_exceeded'          => __( 'This is more than is allowed.', 'casoware-custom-choices' ),
			'required'                => __( 'An answer is required here.', 'casoware-custom-choices' ),
			'inactive_answer'         => __( 'There is an answer, but the rules hide or disable this field.', 'casoware-custom-choices' ),
			'hidden_option'           => __( 'The rules hide the chosen option.', 'casoware-custom-choices' ),
			'multiple_answers'        => __( 'An option is chosen more than once.', 'casoware-custom-choices' ),
			'selection_count'         => __( 'The number of choices is outside the limits.', 'casoware-custom-choices' ),
			'too_short'               => __( 'The text is too short.', 'casoware-custom-choices' ),
			'too_long'                => __( 'The text is too long.', 'casoware-custom-choices' ),
			'invalid_format'          => __( 'The entry has a character or a form that is not allowed.', 'casoware-custom-choices' ),
			'out_of_range'            => __( 'The number is outside the allowed range.', 'casoware-custom-choices' ),
			'invalid_step'            => __( 'The number is not one of the allowed steps.', 'casoware-custom-choices' ),
			'missing_attribute'       => __( 'An attribute of the product is not decided. Choose a value, or let the shopper choose.', 'casoware-custom-choices' ),
			'invalid_attribute'       => __( 'The product does not have this attribute or value.', 'casoware-custom-choices' ),
			'variation_mismatch'      => __( 'The product has no variation with these attributes.', 'casoware-custom-choices' ),
			'incompatible_choice'     => __( 'The product does not fit the other choices.', 'casoware-custom-choices' ),
			'no_valid_choice'         => __( 'Nothing that fits is left to choose.', 'casoware-custom-choices' ),
			'quantity_range'          => __( 'This quantity is not possible.', 'casoware-custom-choices' ),
			'box_size'                => __( 'The number of items does not fill the box.', 'casoware-custom-choices' ),
			'component_only'          => __( 'The product is sold only as a part of others, so it cannot have choices of its own.', 'casoware-custom-choices' ),
			'component_only_detach'   => __( 'The product is sold only as a part of others, so it cannot become an item of its own in the cart.', 'casoware-custom-choices' ),
			'required_choices'        => __( 'The product has required choices of its own, or its definition is paused or damaged. Nobody would be asked for these choices here, so it cannot be offered or added with another product.', 'casoware-custom-choices' ),
			'not_a_component'         => __( 'The product is not approved as a part of others.', 'casoware-custom-choices' ),
			'not_for_sale'            => __( 'The product is not for sale.', 'casoware-custom-choices' ),
			'product_unavailable'     => __( 'The product does not exist, is not published, or is of a type that is not supported.', 'casoware-custom-choices' ),
			'missing_price'           => __( 'The product has no price.', 'casoware-custom-choices' ),
			'missing_sku'             => __( 'The product has no SKU, or another product has the same one.', 'casoware-custom-choices' ),
			'out_of_stock'            => __( 'The product is out of stock.', 'casoware-custom-choices' ),
			'insufficient_stock'      => __( 'There is not enough stock.', 'casoware-custom-choices' ),
			'stale_revision'          => __( 'Somebody changed the definition in the meantime. Load it again before you go on.', 'casoware-custom-choices' ),
			'id_collision'            => __( 'This ID is used twice, here or in another definition for the same product.', 'casoware-custom-choices' ),
			'cycle'                   => __( 'These depend on each other in a circle.', 'casoware-custom-choices' ),
			'invalid_default'         => __( 'The preselected answer is not an allowed one.', 'casoware-custom-choices' ),
			'unreachable'             => __( 'No shopper can ever get past this point, or see it.', 'casoware-custom-choices' ),
			'invalid_reference'       => __( 'This refers to something that does not exist.', 'casoware-custom-choices' ),
			'ambiguous_replacement'   => __( 'Two definitions replace the same one for a product, so nobody can say which one counts.', 'casoware-custom-choices' ),
			'owner_conflict'          => __( 'Another plugin already charges for options of this product. Import its dropdowns, remove them there, or exclude the product from this definition.', 'casoware-custom-choices' ),
			'duplicate_key'           => __( 'There is already a definition with this ID. It may be in the trash.', 'casoware-custom-choices' ),
			'lease_busy'              => __( 'Another save is still running. Please try again in a moment.', 'casoware-custom-choices' ),
			'commit_failed'           => __( 'The change could not be stored. Nothing was changed. Please try again.', 'casoware-custom-choices' ),
			default                   => __( 'This is not possible.', 'casoware-custom-choices' ),
		};
	}

	/** @param string $status Of a definition. */
	public static function status( string $status ): string {
		return match ( $status ) {
			'draft'     => __( 'The definition is a draft that was never published.', 'casoware-custom-choices' ),
			'published' => __( 'The definition is published.', 'casoware-custom-choices' ),
			'paused'    => __( 'The definition is paused.', 'casoware-custom-choices' ),
			default     => __( 'The definition is in the trash.', 'casoware-custom-choices' ),
		};
	}
}
