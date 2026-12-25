<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;

/**
 * The offer of a draft for its author: what the shopper would see, and how it came about. SKUs, balances and rules are
 * in it, so it must never leave a route for staff.
 *
 * Amounts are minor units in the basis in which the shop enters its prices, for all units of a line.
 */
final readonly class PreviewView {
	/**
	 * @param list<Definition> $definitions That were evaluated.
	 * @param ShopView|null    $shop        Null when nothing was evaluated.
	 * @param bool             $reaches     Whether the targets of the draft name the host.
	 */
	public function __construct(
		private Offer $offer,
		private array $definitions,
		private ?ShopView $shop,
		private bool $reaches,
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		$view = new OfferView( $this->offer );
		$plan = $this->offer->plan;

		// A package rule of a definition changes nothing in shipping yet, so what it would do is not shown.
		$is_ruled = array() !== array_filter( $this->definitions, static fn( Definition $definition ): bool => null !== $definition->package );

		return $view->quote() + array(
			'form'  => $view->controls(),
			'staff' => array(
				'reaches'  => $this->reaches,
				'rules'    => $this->rules( $plan->trace['rules'] ?? array() ),
				'prices'   => array_map( self::price( ... ), $plan->lines ?? array(), array_fill( 0, count( $plan->lines ?? array() ), new PriceText( $plan->prices->decimals ?? 2 ) ) ),
				'offers'   => $plan?->is_valid() ? $plan->trace['offers'] ?? array() : array(),
				'stock'    => null === $plan ? array() : $this->stock( $plan ),
				'lines'    => array_map(
					static fn( Line $line ): array => array(
						'path'        => $line->path,
						'sku'         => $line->product->effective_sku,
						'name'        => $line->name,
						'units'       => $line->units,
						'amount'      => $line->amount,
						'fulfillment' => $line->fulfillment?->value,
					),
					$plan->lines ?? array()
				),
				'packages' => $is_ruled ? array() : array_map( static fn( Package $package ): array => $package->to_array(), $plan->packages ?? array() ),
			),
		);
	}

	/**
	 * @param list<array{rule: string, scope: string, holds: bool|null}> $trace
	 * @return list<array{rule: string, reason: string, scope: string, holds: bool|null}>
	 */
	private function rules( array $trace ): array {
		$reasons = array();

		foreach ( $this->definitions as $definition ) {
			$reasons += array_column( $definition->rules, 'reason', 'id' );
		}

		return array_map(
			static fn( array $step ): array => array(
				'rule'   => $step['rule'],
				'reason' => $reasons[ $step['rule'] ] ?? '',
				'scope'  => $step['scope'],
				'holds'  => $step['holds'],
			),
			$trace
		);
	}

	/**
	 * How the catalog price became the price of the line, step by step.
	 *
	 * @return array{path: string, name: string, units: int, mode: string, steps: list<array{step: string, label: string, change: int, amount: int, changeText: string, amountText: string}>}
	 */
	private static function price( Line $line, PriceText $text ): array {
		$changes = array( 'catalog' => array( __( 'Catalog price', 'casoware-custom-choices' ), $line->catalog_amount ) );

		if ( PriceMode::Catalog !== $line->price_mode ) {
			$changes['rule'] = array( self::mode( $line->price_mode ), ( $line->charges['merchandise'] ?? 0 ) - $line->catalog_amount );
		}

		if ( isset( $line->charges['hostDeal'] ) ) {
			$changes['hostDeal'] = array( __( 'Offer for the product', 'casoware-custom-choices' ), $line->charges['hostDeal'] );
		}

		$amount = 0;
		$steps  = array();

		foreach ( $changes as $step => list( $label, $change ) ) {
			$amount += $change;
			$steps[] = array(
				'step'       => $step,
				'label'      => $label,
				'change'     => $change,
				'amount'     => $amount,
				'changeText' => $text->write( $change ),
				'amountText' => $text->write( $amount ),
			);
		}

		return array(
			'path'  => $line->path,
			'name'  => $line->name,
			'units' => $line->units,
			'mode'  => $line->price_mode->value,
			'steps' => $steps,
		);
	}

	private static function mode( PriceMode $mode ): string {
		return match ( $mode ) {
			PriceMode::Catalog        => __( 'Catalog price', 'casoware-custom-choices' ),
			PriceMode::Included       => __( 'Included in the price of the product', 'casoware-custom-choices' ),
			PriceMode::Fixed          => __( 'Fixed price', 'casoware-custom-choices' ),
			PriceMode::AmountOff      => __( 'Amount off', 'casoware-custom-choices' ),
			PriceMode::PercentOff     => __( 'Percentage off', 'casoware-custom-choices' ),
			PriceMode::PercentPayable => __( 'Percentage of the catalog price', 'casoware-custom-choices' ),
			PriceMode::PercentOfHost  => __( 'Percentage of the price of the product', 'casoware-custom-choices' ),
			PriceMode::Answer         => __( 'Amount that the shopper enters', 'casoware-custom-choices' ),
		};
	}

	/**
	 * Who counts the units, with the balance. A product without a count is in the list as well.
	 *
	 * @return list<array{ownerId: int, name: string, needed: int, available: int|null, tracked: bool}>
	 */
	private function stock( Plan $plan ): array {
		$stock = array();

		foreach ( $plan->demand as $demand ) {
			$stock[] = array(
				'ownerId'   => $demand->owner_id,
				'name'      => $this->name( $demand->owner_id ),
				'needed'    => $demand->units,
				'available' => $demand->available,
				'tracked'   => true,
			);
		}

		$untracked = array();

		foreach ( $plan->lines as $line ) {
			if ( null === $line->product->stock_owner_id ) {
				$id               = $line->product->concrete_id();
				$untracked[ $id ] = ( $untracked[ $id ] ?? 0 ) + $line->units;
			}
		}

		foreach ( $untracked as $id => $units ) {
			$stock[] = array(
				'ownerId'   => $id,
				'name'      => $this->name( $id ),
				'needed'    => $units,
				'available' => null,
				'tracked'   => false,
			);
		}

		return $stock;
	}

	/** The balance can belong to a parent that the evaluation did not need. */
	private function name( int $id ): string {
		return $this->shop?->catalog->product( $id )->name ?? (string) get_post_field( 'post_title', $id, 'raw' );
	}
}
