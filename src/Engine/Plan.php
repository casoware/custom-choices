<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Definition\PackageRule;
use Casoware\CustomChoices\Engine\Plan\Adjustment;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\Change;
use Casoware\CustomChoices\Engine\Plan\ControlView;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\Package;
use Casoware\CustomChoices\Engine\Plan\StockDemand;
use stdClass;

/**
 * The result of an evaluation: either what has to be bought, or why it cannot be bought.
 *
 * With issues there are no lines, adjustments, packages or fingerprints; the controls and answers are there
 * all the same, for the form. quote() and form() are for everyone. The demand, the trace, to_array() and the
 * SKUs of the lines are for staff and for the server itself.
 */
final readonly class Plan {
	/**
	 * @param Selection             $selection         Normalized, unless it does not fit the definitions at all.
	 * @param string                $revisions         Of the definitions that were evaluated: `id@revision`, joined with +.
	 * @param array<string, string> $content_hashes    By `id@revision`.
	 * @param list<Issue>           $issues            Of the first phase that has any.
	 * @param list<ControlView>     $controls          In display order.
	 * @param list<Answer>          $answers           In display order, omitted ones included.
	 * @param list<Line>            $lines             The host first, then in display order.
	 * @param list<Adjustment>      $adjustments
	 * @param list<StockDemand>     $demand            By stock owner, in the order of the lines.
	 * @param list<Package>         $packages
	 * @param int|null              $subtotal          Minor units before coupons, shipping and tax.
	 * @param string|null           $fingerprint       Same meaning, same fingerprint: selection and lines without revision and prices.
	 * @param string|null           $quote_fingerprint Same offer, same fingerprint: also revision, prices, currency and price list.
	 * @param array<string, mixed>  $trace             How the result came about. Staff only.
	 * @param PackageRule|null      $package           That the packages follow.
	 * @param array<string, string> $names             Of the host and its parts by path, also with issues, for messages. Empty for a
	 *                                                 product that is not published.
	 */
	public function __construct(
		public Selection $selection,
		public string $revisions,
		public array $content_hashes,
		public PriceContext $prices,
		public array $issues,
		public array $controls,
		public array $answers,
		public array $lines,
		public array $adjustments,
		public array $demand,
		public array $packages,
		public ?int $subtotal,
		public ?string $fingerprint,
		public ?string $quote_fingerprint,
		public array $trace,
		public ?PackageRule $package = null,
		public array $names = array(),
	) {}

	public function is_valid(): bool {
		return array() === $this->issues;
	}

	public function line( string $path ): ?Line {
		foreach ( $this->lines as $line ) {
			if ( $line->path === $path ) {
				return $line;
			}
		}

		return null;
	}

	/**
	 * What an answer adds and shoppers see as an item of its own all the same.
	 *
	 * @return list<string> Paths.
	 */
	public function items(): array {
		return array_column( array_filter( $this->lines, static fn( Line $line ): bool => $line->as_item ), 'path' );
	}

	/**
	 * The offer for everyone. The caller adds what belongs to its channel, such as messages and a sequence number.
	 *
	 * @return array<string, mixed>
	 */
	public function quote(): array {
		$adjustments = new stdClass();

		foreach ( $this->adjustments as $adjustment ) {
			$adjustments->{$adjustment->id} = $adjustment->amount;
		}

		return array(
			'revision'          => $this->revisions,
			'currency'          => $this->prices->currency,
			'decimals'          => $this->prices->decimals,
			'valid'             => $this->is_valid(),
			'issues'            => self::arrays( $this->issues ),
			'adjustments'       => $adjustments,
			'lines'             => array_map( static fn( Line $line ): array => $line->public_data(), $this->lines ),
			'preCouponSubtotal' => $this->subtotal,
			'taxIncluded'       => $this->prices->tax_included,
			'quoteFingerprint'  => $this->quote_fingerprint,
		);
	}

	/**
	 * The controls for everyone.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function form(): array {
		return self::arrays( $this->controls );
	}

	/**
	 * Answers that may be shown in the cart, on receipts and to other plugins.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function public_answers(): array {
		return array_values( array_filter( array_map( static fn( Answer $answer ): ?array => $answer->public_data(), $this->answers ) ) );
	}

	/**
	 * What a cart has to keep of a valid plan so that change_since() can judge a later one. What is an ordinary row of
	 * the cart is not in the amounts: its price is a matter of the shop.
	 *
	 * @return array{fingerprint: string|null, basis: string, amounts: array<string, int>}
	 */
	public function record(): array {
		return array(
			'fingerprint' => $this->fingerprint,
			'basis'       => $this->basis(),
			'amounts'     => $this->linked_amounts(),
		);
	}

	/**
	 * What a cart has to keep so that a shipping method gets to see these packages.
	 *
	 * @return array{mode: string, grams?: int, containers?: int, size?: array{int, int, int}, shippingClass?: int}|null Null when
	 *         they are as without a rule. `containers` is there when something is assembled, `grams` when its weight is not that
	 *         of the host.
	 */
	public function packing(): ?array {
		if ( null === $this->package || PackageRule::HOST === $this->package->mode ) {
			return null;
		}

		$packing = array( 'mode' => $this->package->mode );

		foreach ( PackageRule::ASSEMBLED === $this->package->mode ? $this->packages : array() as $package ) {
			if ( Package::ASSEMBLY === $package->id ) {
				$packing += array( 'containers' => $package->containers )
					+ ( in_array( $this->package->weight, array( 'fixed', 'tare_plus_parts' ), true ) ? array( 'grams' => $package->grams ) : array() )
					+ ( null === $package->size ? array() : array( 'size' => $package->size ) )
					+ ( null === $package->shipping_class ? array() : array( 'shippingClass' => $package->shipping_class ) );
			}
		}

		return $packing;
	}

	/**
	 * What changed since a plan of the same group was accepted. Amounts in another currency or from another
	 * price list cannot be compared, so the shopper has to accept them.
	 *
	 * @param array{fingerprint: string|null, basis: string, amounts: array<string, int>} $record From record().
	 */
	public function change_since( array $record ): Change {
		if ( ! $this->is_valid() || $record['fingerprint'] !== $this->fingerprint ) {
			return Change::Blocked;
		}

		if ( $record['basis'] !== $this->basis() ) {
			return Change::Dearer;
		}

		// Both have the same paths, because the fingerprint covers them.
		$amounts = $this->linked_amounts();

		return match ( true ) {
			array() === array_diff_assoc( $record['amounts'], $amounts ) => Change::None,
			array_sum( $amounts ) <= array_sum( $record['amounts'] )     => Change::Cheaper,
			default                                                      => Change::Dearer,
		};
	}

	/**
	 * Everything, for staff and the order snapshot.
	 *
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'selection'       => Json::decode( $this->selection->canonical_json(), null, 16 ),
			'contentHashes'   => (object) $this->content_hashes,
			'controls'        => $this->form(),
			'answers'         => self::arrays( $this->answers ),
			'adjustments'     => self::arrays( $this->adjustments ),
			'lines'           => self::arrays( $this->lines ),
			'demand'          => self::arrays( $this->demand ),
			'packages'        => self::arrays( $this->packages ),
			'trace'           => $this->trace,
			'planFingerprint' => $this->fingerprint,
			'priceList'       => $this->prices->name,
		) + $this->quote();
	}

	/**
	 * The same input gives the same bytes.
	 */
	public function canonical_json(): string {
		return Json::canonical( $this->to_array() );
	}

	/**
	 * @return array<string, int> Minor units by path, without the lines that are ordinary rows.
	 */
	private function linked_amounts(): array {
		return array_column( array_filter( $this->lines, static fn( Line $line ): bool => ! $line->independent ), 'amount', 'path' );
	}

	private function basis(): string {
		return Json::hash( $this->prices->basis() );
	}

	/**
	 * @param list<Issue|ControlView|Answer|Adjustment|Line|StockDemand|Package> $items
	 * @return list<array<string, mixed>>
	 */
	private static function arrays( array $items ): array {
		return array_map( static fn( Issue|ControlView|Answer|Adjustment|Line|StockDemand|Package $item ): array => $item->to_array(), $items );
	}
}
