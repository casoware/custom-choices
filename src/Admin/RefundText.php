<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Refund\Account;
use Casoware\CustomChoices\Refund\Attempt;
use Casoware\CustomChoices\Refund\Cause;
use Casoware\CustomChoices\Refund\Doubt;
use Casoware\CustomChoices\Refund\Obstacle;
use Casoware\CustomChoices\Refund\Payment;
use Casoware\CustomChoices\Refund\Problem;
use Casoware\CustomChoices\Refund\RefundRefused;
use Casoware\CustomChoices\Refund\Schedule;
use Casoware\CustomChoices\Refund\Sold;
use Casoware\CustomChoices\Refund\Verdict;
use WC_Order;
use WC_Order_Refund;

/** What the refund panel says about amounts, and why something is not possible. Plain text. */
final class RefundText {
	/**
	 * @param int              $minor Minor units.
	 * @param Schedule|Attempt $paid  Knows the currency.
	 */
	public static function money( int $minor, Schedule|Attempt $paid ): string {
		$price = wc_price(
			$minor / 10 ** $paid->decimals,
			array(
				'currency' => $paid->currency,
				'decimals' => $paid->decimals,
			)
		);

		return self::plain( $price );
	}

	/** The amount of a refund that was made before, when the lines that it was for are gone. */
	public static function refunded( int $refund_id ): string {
		$refund = wc_get_order( $refund_id );

		return $refund instanceof WC_Order_Refund ? self::plain( wc_price( (float) $refund->get_amount( 'edit' ), array( 'currency' => $refund->get_currency() ) ) ) : '';
	}

	public static function doubt( Doubt $doubt ): string {
		return match ( $doubt->cause ) {
			Cause::NotRecorded  => __( 'This order does not say exactly what was paid for each part, so the refund cannot be divided here. Use the refund of WooCommerce.', 'casoware-custom-choices' ),
			Cause::ItemsChanged => __( 'Items of this product were changed after the purchase, so what was paid for each part is not known. Use the refund of WooCommerce.', 'casoware-custom-choices' ),
			Cause::CurrencyChanged => __( 'The order is in another currency now than when it was paid, so what was paid for each part is not known. Use the refund of WooCommerce.', 'casoware-custom-choices' ),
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
			Problem::NotStored   => __( 'The shop could not note down the refund, so the payment provider was not asked. Nothing was refunded.', 'casoware-custom-choices' ),
			Problem::Lost        => __( 'The payment provider was asked, but the refund could not be completed. Do not refund it again before you have looked it up and answered below.', 'casoware-custom-choices' ),
			Problem::Gone        => __( 'The payment provider was asked and may have returned the money, but the order was deleted for good in the meantime, so the shop has no record of the refund. Look the payment up in your account with the payment provider.', 'casoware-custom-choices' ),
			Problem::Unsettled   => __( 'Nothing was refunded now, because an earlier refund of this product is still open. Look it up and answer below first.', 'casoware-custom-choices' ),
			Problem::Settled     => __( 'Nothing was changed. This was answered already, or something else is known now.', 'casoware-custom-choices' ),
			Problem::NoRoom      => __( 'The refund cannot be recorded, because the order has changed since: it does not have these units and amounts left. Nothing was changed.', 'casoware-custom-choices' ),
		};
	}

	/** Why units of a line do not go back into stock, and what staff can do. */
	public static function obstacle( Obstacle $obstacle, string $name, Sold $sold ): string {
		return match ( $obstacle ) {
			/* translators: 1: name of a product, 2: name of the product that was sold, 3: its SKU. */
			Obstacle::Product => sprintf( __( 'Not put back into stock: %1$s. The customer bought %2$s (SKU %3$s), but the order names another product now. If you have the units back, correct the stock at the product yourself.', 'casoware-custom-choices' ), $name, $sold->name, '' === $sold->sku ? '–' : $sold->sku ),
			/* translators: %s: name of a product. */
			Obstacle::Owner   => sprintf( __( 'Not put back into stock: %s. It is not certain that its units were taken from the stock that counts them now, for example because a variation has a stock of its own since. If you have the units back, correct the stock at the product yourself.', 'casoware-custom-choices' ), $name ),
		};
	}

	/** After a refund whose units did not all go back as the preview said. */
	public static function unstocked(): string {
		return __( 'Some units were not put back into stock here, because an item or its product was changed in the meantime. Check the stock.', 'casoware-custom-choices' );
	}

	/**
	 * After a refund that is not recorded, although units of it went back into stock.
	 *
	 * @param array<string, int> $units Of the whole product, by path. See Restock::free().
	 * @return string Empty without units.
	 */
	public static function in_stock( array $units, Account $account ): string {
		return array() === $units
			? ''
			/* translators: %s: names of products with their units. */
			: sprintf( __( 'These units are in stock again already: %s. The next refund of them here takes that into account and does not put them back a second time.', 'casoware-custom-choices' ), self::goods( $units, $account->names() ) );
	}

	/**
	 * @param array<string, int>    $units By path.
	 * @param array<string, string> $names By path.
	 */
	public static function goods( array $units, array $names ): string {
		/* translators: 1: name of a product, 2: number of units. */
		return implode( ', ', array_map( static fn( string $path, int $count ): string => sprintf( __( '%1$s × %2$d', 'casoware-custom-choices' ), $names[ $path ], $count ), array_keys( $units ), $units ) );
	}

	/** Which attempt it is, and what is known about it. */
	public static function attempt( Attempt $attempt, WC_Order $order ): string {
		$text = $attempt->is_paid
			/* translators: 1: amount, 2: name of the payment method, 3: date and time. */
			? __( 'The refund of %1$s via %2$s on %3$s was interrupted. The payment provider has returned the money, but the refund is not complete in the shop.', 'casoware-custom-choices' )
			/* translators: 1: amount, 2: name of the payment method, 3: date and time. */
			: __( 'The refund of %1$s via %2$s on %3$s was interrupted, and the shop does not know whether the money was returned.', 'casoware-custom-choices' );

		return sprintf( $text, self::money( $attempt->gross(), $attempt ), self::method( $attempt->payment ?? Payment::of( $order ) ), self::moment( $attempt ) );
	}

	/** For the notes of the order, after staff have answered. */
	public static function verdict( Verdict $verdict, Attempt $attempt, Account $account, int $refund_id ): string {
		$text = match ( $attempt->is_paid && Verdict::Paid === $verdict ? null : $verdict ) {
			/* translators: 1: amount, 2: name of the payment method, 3: date and time, 4: number of a refund. */
			null             => __( 'The refund of %1$s via %2$s on %3$s was interrupted after the money was returned. It is now complete as refund #%4$d, and the payment provider was not asked again.', 'casoware-custom-choices' ),
			/* translators: 1: amount, 2: name of the payment method, 3: date and time, 4: number of a refund. */
			Verdict::Paid    => __( 'The refund of %1$s via %2$s on %3$s was looked up: the money was returned. It is recorded as refund #%4$d, and the payment provider was not asked again.', 'casoware-custom-choices' ),
			/* translators: 1: amount, 2: name of the payment method, 3: date and time. */
			Verdict::NotPaid => __( 'The refund of %1$s via %2$s on %3$s was looked up: the money was not returned. Nothing is recorded, and it can be refunded again.', 'casoware-custom-choices' ),
			Verdict::Noted   => self::is_unrecorded( $account, $attempt )
				/* translators: 1: amount, 2: name of the payment method, 3: date and time. */
				? __( 'The refund of %1$s via %2$s on %3$s was looked up: the money was returned. WooCommerce cannot record it, because the order was changed since. This note is the only record of it.', 'casoware-custom-choices' )
				/* translators: 1: amount, 2: name of the payment method, 3: date and time. */
				: __( 'The refund of %1$s via %2$s on %3$s was looked up: the money was returned, and the order has a refund for it already. Nothing more is recorded.', 'casoware-custom-choices' ),
		};

		return sprintf( $text, self::money( $attempt->gross(), $attempt ), self::method( $attempt->payment ?? Payment::of( $account->order ) ), self::moment( $attempt ), $refund_id );
	}

	/** Whether staff can only say that the money of an attempt was returned, because the order lost its items or got another currency. */
	public static function is_unrecorded( Account $account, Attempt $attempt ): bool {
		return ! $account->can_record( $attempt ) && ( array() !== $account->gone( $attempt ) || $attempt->currency !== $account->order->get_currency() );
	}

	/** Name of a payment method. */
	public static function method( Payment $payment ): string {
		return '' === $payment->title ? $payment->method : $payment->title;
	}

	/** Whom the money comes from: the payment method and the number of the payment. */
	public static function payment( Payment $payment ): string {
		return '' === $payment->transaction
			? self::method( $payment )
			/* translators: 1: name of the payment method, 2: the number that the payment provider gave the payment. */
			: sprintf( __( '%1$s, transaction ID %2$s', 'casoware-custom-choices' ), self::method( $payment ), $payment->transaction );
	}

	/** When the payment provider was asked, in the time of the shop. */
	public static function moment( Attempt $attempt ): string {
		/* translators: 1: date, 2: time. */
		return sprintf( __( '%1$s at %2$s', 'casoware-custom-choices' ), wp_date( wc_date_format(), $attempt->at ), wp_date( wc_time_format(), $attempt->at ) );
	}

	/** Without HTML. */
	private static function plain( string $price ): string {
		return html_entity_decode( wp_strip_all_tags( $price ), ENT_QUOTES, 'UTF-8' );
	}
}
