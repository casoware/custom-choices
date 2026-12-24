<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Refund\Cause;
use Casoware\CustomChoices\Refund\Doubt;
use Casoware\CustomChoices\Refund\Problem;
use Casoware\CustomChoices\Refund\RefundRefused;
use Casoware\CustomChoices\Refund\Schedule;

/** What the refund panel says about amounts, and why something is not possible. Plain text. */
final class RefundText {
	/** @param int $minor Minor units. */
	public static function money( int $minor, Schedule $schedule ): string {
		$price = wc_price(
			$minor / 10 ** $schedule->decimals,
			array(
				'currency' => $schedule->currency,
				'decimals' => $schedule->decimals,
			)
		);

		return html_entity_decode( wp_strip_all_tags( $price ), ENT_QUOTES, 'UTF-8' );
	}

	public static function doubt( Doubt $doubt ): string {
		return match ( $doubt->cause ) {
			Cause::NotRecorded  => __( 'This order does not say exactly what was paid for each part, so the refund cannot be divided here. Use the refund of WooCommerce.', 'casoware-custom-choices' ),
			Cause::ItemsChanged => __( 'Items of this product were changed after the purchase, so what was paid for each part is not known. Use the refund of WooCommerce.', 'casoware-custom-choices' ),
			/* translators: %s: number of a refund. */
			Cause::Unassigned   => sprintf( __( 'Refund #%s returned money without naming items. Nobody can tell what it was for, so the rest cannot be divided here. Use the refund of WooCommerce.', 'casoware-custom-choices' ), $doubt->about ),
			Cause::Overpaid     => __( 'More was refunded for a part than was paid for it, so the rest cannot be divided here. Use the refund of WooCommerce.', 'casoware-custom-choices' ),
			/* translators: %s: number of a refund. */
			Cause::OffSchedule  => sprintf( __( 'Refund #%s was made elsewhere and returned other amounts than its units had cost, so it is no longer clear what a single unit is worth. What is left of each part is certain, so all of it can be refunded.', 'casoware-custom-choices' ), $doubt->about ),
			/* translators: %s: name of a fee or another item of the order. */
			Cause::Deduction    => sprintf( __( 'The order was reduced by "%s", which belongs to no product. Decide yourself how much goes back.', 'casoware-custom-choices' ), $doubt->about ),
			Cause::Exhausted    => __( 'Less is left to refund in the order than for this product, because more was refunded for other items than they had cost. Decide yourself how much goes back.', 'casoware-custom-choices' ),
		};
	}

	/** @param array<string, string> $names Of the lines, by path. */
	public static function problem( RefundRefused $refused, array $names ): string {
		return match ( $refused->problem ) {
			Problem::Unavailable => __( 'This cannot be refunded here any more. Close the refund and open it again.', 'casoware-custom-choices' ),
			Problem::Nothing     => __( 'Enter at least one unit.', 'casoware-custom-choices' ),
			/* translators: %s: name of a product. */
			Problem::Units       => sprintf( __( 'Enter a whole number that is not larger than what is left: %s', 'casoware-custom-choices' ), $names[ $refused->detail ] ?? $refused->detail ),
			Problem::Amount      => __( 'Enter an amount that is not larger than what is left.', 'casoware-custom-choices' ),
			Problem::Changed     => __( 'The order has changed since the preview. Nothing was refunded. Check the new amounts.', 'casoware-custom-choices' ),
			Problem::Busy        => __( 'Another refund of this order is running. Nothing was refunded. Try again in a few minutes.', 'casoware-custom-choices' ),
			Problem::NoGateway   => __( 'The payment method cannot return the money. Nothing was refunded.', 'casoware-custom-choices' ),
			/* translators: %s: message of WooCommerce or of the payment provider. */
			Problem::Failed      => sprintf( __( 'The refund failed and was not noted in the order. The message was: %s', 'casoware-custom-choices' ), $refused->detail ),
		};
	}
}
