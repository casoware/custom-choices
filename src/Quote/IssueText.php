<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan;

/**
 * Says an issue in the language of the shopper. Whoever prints the text escapes it.
 */
final class IssueText {
	private const MAX_NAMES = 3;

	/**
	 * @param list<Issue> $issues
	 * @param Plan|null   $plan   Knows what the shopper calls each control.
	 * @return list<string> Without repetitions.
	 */
	public static function all( array $issues, ?Plan $plan = null ): array {
		$labels = array_column( $plan->controls ?? array(), 'label', 'path' );

		return array_values( array_unique( array_map( static fn( Issue $issue ): string => self::labeled( (string) ( $labels[ $issue->path ] ?? '' ), self::about_products( $issue, $plan ) ?? self::text( $issue ) ), $issues ) ) );
	}

	/**
	 * @param string $label Of the control that has the issue; empty when it is about the whole build.
	 */
	private static function labeled( string $label, string $text ): string {
		/* translators: 1: name of a choice, 2: what is wrong with it. */
		return '' === $label ? $text : sprintf( __( '%1$s: %2$s', 'casoware-custom-choices' ), $label, $text );
	}

	/** What the products of the choice say better than the code of the issue. */
	private static function about_products( Issue $issue, ?Plan $plan ): ?string {
		if ( OfferedProducts::is_withdrawn( $issue, $plan ) ) {
			return __( 'This product is no longer offered.', 'casoware-custom-choices' );
		}

		$missing = OfferedProducts::missing( $issue, $plan );
		$names   = array_filter( array_column( $missing, 'name' ) );
		$is_out  = array() === array_filter( $missing, static fn( array $product ): bool => ! OfferedProducts::is_out_of_stock( $product ) );

		return match ( true ) {
			array() === $missing => null,
			// Of a product that is not published, not even the name is told. A long list says no more than a sentence.
			array() === $names, count( $names ) > self::MAX_NAMES => $is_out ? self::stock( 0 ) : self::text( new Issue( IssueCode::ProductUnavailable ) ),
			/* translators: %s: names of products. */
			$is_out              => sprintf( _n( '%s is out of stock.', '%s are out of stock.', count( $names ), 'casoware-custom-choices' ), wp_sprintf( '%l', $names ) ),
			/* translators: %s: names of products. */
			default              => sprintf( _n( '%s is not available at the moment.', '%s are not available at the moment.', count( $names ), 'casoware-custom-choices' ), wp_sprintf( '%l', $names ) ),
		};
	}

	private static function text( Issue $issue ): string {
		return match ( $issue->error ) {
			IssueCode::Required             => __( 'Please make a choice.', 'casoware-custom-choices' ),
			IssueCode::InactiveAnswer       => __( 'This choice is not available together with your other choices.', 'casoware-custom-choices' ),
			IssueCode::HiddenOption         => __( 'This option is no longer offered.', 'casoware-custom-choices' ),
			IssueCode::MultipleAnswers      => __( 'Please choose each option only once.', 'casoware-custom-choices' ),
			IssueCode::SelectionCount       => __( 'Please check the number of your choices.', 'casoware-custom-choices' ),
			IssueCode::TooShort             => __( 'The text is too short.', 'casoware-custom-choices' ),
			IssueCode::TooLong              => __( 'The text is too long.', 'casoware-custom-choices' ),
			IssueCode::InvalidFormat        => __( 'The entry has a character or a form that is not allowed.', 'casoware-custom-choices' ),
			IssueCode::OutOfRange           => __( 'The number is outside the allowed range.', 'casoware-custom-choices' ),
			IssueCode::InvalidStep          => __( 'The number is not one of the allowed steps.', 'casoware-custom-choices' ),
			IssueCode::MissingAttribute     => __( 'Please choose all options of the product.', 'casoware-custom-choices' ),
			IssueCode::InvalidAttribute,
			IssueCode::VariationMismatch    => __( 'This combination of options does not exist. Please choose again.', 'casoware-custom-choices' ),
			IssueCode::IncompatibleChoice   => __( 'This product does not fit your other choices.', 'casoware-custom-choices' ),
			IssueCode::NoValidChoice        => __( 'Nothing that fits your other choices is available.', 'casoware-custom-choices' ),
			IssueCode::QuantityRange        => __( 'This quantity is not possible.', 'casoware-custom-choices' ),
			IssueCode::BoxSize              => __( 'The number of items does not fill the box.', 'casoware-custom-choices' ),
			IssueCode::ComponentOnly,
			IssueCode::ComponentOnlyDetach  => __( 'This product is only available as part of another product.', 'casoware-custom-choices' ),
			IssueCode::RequiredChoices      => __( 'This product has choices of its own. Please buy it on its own page.', 'casoware-custom-choices' ),
			IssueCode::NotAComponent,
			IssueCode::NotForSale,
			IssueCode::ProductUnavailable,
			IssueCode::OwnerConflict,
			IssueCode::MissingPrice,
			IssueCode::MissingSku,
			IssueCode::IdCollision,
			IssueCode::Cycle,
			IssueCode::AmbiguousReplacement => __( 'This product is not available at the moment.', 'casoware-custom-choices' ),
			IssueCode::OutOfStock           => __( 'This product is out of stock.', 'casoware-custom-choices' ),
			IssueCode::InsufficientStock    => self::stock( $issue->remaining ?? 0 ),
			IssueCode::StaleRevision        => __( 'The options of this product have changed. Please check your choices.', 'casoware-custom-choices' ),
			IssueCode::QuoteChanged         => __( 'The price or the contents have changed. Please check them before you go on.', 'casoware-custom-choices' ),
			IssueCode::CartConflict         => __( 'Your cart was changed in the meantime. Please check it and try again.', 'casoware-custom-choices' ),
			IssueCode::RequestConflict      => __( 'This request was already used for something else. Please try again.', 'casoware-custom-choices' ),
			IssueCode::GroupGone            => __( 'This product is no longer in your cart.', 'casoware-custom-choices' ),
			IssueCode::LinkedItem           => __( 'This item belongs to a configured product and cannot be bought or changed on its own.', 'casoware-custom-choices' ),
			IssueCode::LeaseBusy            => __( 'Your cart is busy with another change. Please try again.', 'casoware-custom-choices' ),
			IssueCode::CommitFailed         => __( 'Your cart could not be changed. Nothing was added or removed. Please try again.', 'casoware-custom-choices' ),
			IssueCode::RateLimited          => __( 'Too many requests. Please wait a moment.', 'casoware-custom-choices' ),
			default                         => __( 'Your choices could not be read. Please open the product page again.', 'casoware-custom-choices' ),
		};
	}

	private static function stock( int $remaining ): string {
		if ( $remaining < 1 ) {
			return __( 'There is not enough stock.', 'casoware-custom-choices' );
		}

		/* translators: %s: number of units. */
		return sprintf( _n( 'There is not enough stock. %s unit is left.', 'There is not enough stock. %s units are left.', $remaining, 'casoware-custom-choices' ), number_format_i18n( $remaining ) );
	}
}
