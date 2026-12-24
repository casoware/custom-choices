<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/**
 * For whom and in what the prices of a snapshot are.
 */
final readonly class PriceContext {
	/**
	 * @param string       $currency     Such as USD.
	 * @param int          $decimals     Of the currency.
	 * @param bool         $tax_included Whether the amounts contain tax, as the shop enters its prices.
	 * @param list<string> $roles        Of the customer; empty for a guest.
	 * @param string       $name         Names the price list of the customer; empty for the ordinary prices.
	 * @param bool         $tax_exempt   Whether the customer pays no tax. The amounts stay as the shop enters them.
	 */
	public function __construct(
		public string $currency,
		public int $decimals,
		public bool $tax_included = false,
		public array $roles = array(),
		public string $name = '',
		public bool $tax_exempt = false,
	) {}

	/**
	 * What has to be equal before two amounts can be compared.
	 *
	 * @return array{currency: string, decimals: int, taxIncluded: bool, taxRemoved: bool, priceList: string}
	 */
	public function basis(): array {
		return array(
			'currency'    => $this->currency,
			'decimals'    => $this->decimals,
			'taxIncluded' => $this->tax_included,
			// Without tax in the amounts, an exemption does not change what they mean.
			'taxRemoved'  => $this->tax_included && $this->tax_exempt,
			'priceList'   => $this->name,
		);
	}
}
