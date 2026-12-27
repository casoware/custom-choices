<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Policy\Denial;
use Casoware\CustomChoices\Policy\PurchaseGuard;
use Casoware\CustomChoices\Quote\CartRows;
use Casoware\CustomChoices\Quote\Offer;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use WC_Cart;
use WP_Error;

/**
 * Evaluates the groups of a loaded cart again, once per request that shows the cart, the checkout or the cart API,
 * and keeps the checkout closed while a group or a row may not be paid for.
 *
 * Products, prices, stock and definitions change while a cart waits. Nothing is dropped and nothing becomes dearer
 * without the shopper.
 */
final class Assessor {
	/** @var array<string, Assessment> By group. */
	private array $found = array();

	private bool $is_running = false;

	public function __construct(
		private readonly QuoteService $quotes,
		private readonly GroupWriter $writer,
		private readonly RowPrices $prices,
		private readonly PurchaseGuard $guard,
	) {}

	public function register(): void {
		add_action( 'woocommerce_load_cart_from_session', array( $this, 'forget' ) );
		add_action( 'woocommerce_cart_loaded_from_session', array( $this, 'drop_outdated' ), 5 );

		// The cart page, the checkout page and the classic checkout itself ask here, before WooCommerce checks the rows.
		add_action( 'woocommerce_check_cart_items', array( $this, 'check_classic' ), 0 );

		// Every response of the Store API with a cart, and its checkout.
		add_action( 'woocommerce_store_api_cart_errors', array( $this, 'check_store_api' ), 10, 2 );
	}

	/** Another cart is loaded. */
	public function forget(): void {
		$this->found = array();
	}

	/**
	 * A group was just written, or removed.
	 *
	 * @param Offer|null $offer Its evaluation; null when it has to be evaluated again.
	 */
	public function note( string $group_id, ?Offer $offer ): void {
		unset( $this->found[ $group_id ] );

		if ( null !== $offer ) {
			$this->found[ $group_id ] = new Assessment( GroupState::Ok, null, $offer );
		}
	}

	/** Rows of an older version that a saved cart brought back beside the group that replaced it. */
	public function drop_outdated( WC_Cart $cart ): void {
		$outdated = GroupGraph::outdated( $cart->cart_contents );

		if ( array() !== $outdated ) {
			$cart->set_cart_contents( array_diff_key( $cart->cart_contents, array_flip( $outdated ) ) );
			$cart->calculate_totals();
		}
	}

	/**
	 * The groups of the cart with their assessment.
	 *
	 * @return array<string, Group> By ID.
	 */
	public function groups( WC_Cart $cart ): array {
		$this->run( $cart, null );

		return array_map( fn( Group $group ): Group => isset( $this->found[ $group->id ] ) ? $group->with( $this->found[ $group->id ] ) : $group, GroupGraph::read( $cart->cart_contents ) );
	}

	/** One group with its assessment, without evaluating the others. */
	public function group( WC_Cart $cart, string $group_id ): ?Group {
		$this->run( $cart, $group_id );
		$group = GroupGraph::read( $cart->cart_contents )[ $group_id ] ?? null;

		return null !== $group && isset( $this->found[ $group_id ] ) ? $group->with( $this->found[ $group_id ] ) : $group;
	}

	public function check_classic(): void {
		foreach ( $this->refusals( WC()->cart ) as $refusal ) {
			wc_add_notice( esc_html( $refusal->getMessage() ), 'error' );
		}
	}

	public function check_store_api( WP_Error $errors, WC_Cart $cart ): void {
		foreach ( $this->refusals( $cart ) as $refusal ) {
			$errors->add( $refusal->getErrorCode(), $refusal->getMessage(), $refusal->getAdditionalData() );
		}
	}

	/**
	 * @param string|null $only Null for every group.
	 */
	private function run( WC_Cart $cart, ?string $only ): void {
		// An adopted price leads to a calculation, and that can lead here again.
		if ( $this->is_running ) {
			return;
		}

		$this->is_running = true;
		$is_stale         = false;

		try {
			$groups = array_filter( GroupGraph::read( $cart->cart_contents ), fn( Group $group ): bool => ! isset( $this->found[ $group->id ] ) && ( null === $only || $only === $group->id ) );
			$offers = $this->quotes->again_all( array_map( static fn( Group $group ): string => $group->selection, array_filter( $groups, static fn( Group $group ): bool => null !== $group->host_key && null !== $group->record ) ) );

			foreach ( $groups as $id => $group ) {
				$this->found[ $id ] = $this->with_form( $cart, $group, $this->assess( $cart, $group, $offers[ $id ] ?? null ) );
				$is_stale           = $is_stale || $this->found[ $id ]->is_reduced || $this->found[ $id ]->is_repacked;
			}

			if ( $is_stale ) {
				$cart->calculate_totals();
			} else {
				$this->prices->verify_all( $cart );
			}
		} finally {
			$this->is_running = false;
		}

		foreach ( $this->found as $id => $assessment ) {
			if ( GroupState::Ok === $assessment->state && ! $this->prices->is_verified( (string) $id ) ) {
				$this->found[ $id ] = new Assessment( GroupState::Blocked, Rejection::because( 'quote_changed', '', $assessment->offer ), $assessment->offer, is_off: true, has_form: $assessment->has_form );
			}
		}
	}

	/** A group that is in order under a definition has its form. For any other one it has to be looked up. */
	private function with_form( WC_Cart $cart, Group $group, Assessment $found ): Assessment {
		if ( GroupState::Blocked !== $found->state && '' !== (string) $found->offer?->plan?->revisions ) {
			return $found;
		}

		// Another plugin charges for the options of this product, whatever variation the shopper would take instead.
		$is_owned = 'owner_conflict' === $found->reason?->code();
		$product  = null === $group->host_key ? 0 : (int) $cart->cart_contents[ $group->host_key ]['product_id'];

		return ! $is_owned && HostForm::is_shown( $this->quotes, $product ) ? $found : $found->without_form( null !== $found->reason && HostForm::is_plain( $this->quotes, $product ) );
	}

	/**
	 * @param Offer|null $offer What the group buys now. Null when it does not say what it is.
	 */
	private function assess( WC_Cart $cart, Group $group, ?Offer $offer ): Assessment {
		if ( null === $group->host_key || null === $group->record || null === $offer ) {
			return new Assessment( GroupState::Blocked, Rejection::because( 'linked_item', $group->broken[0] ?? '' ), null );
		}

		$change = $offer->change_since( $group->record );

		if ( array() !== $offer->issues ) {
			return new Assessment( GroupState::Blocked, Rejection::with( $offer->issues, $offer ), $offer );
		}

		if ( ! $group->is_complete() ) {
			return new Assessment( GroupState::Blocked, Rejection::because( 'linked_item', $group->broken[0], $offer ), $offer );
		}

		if ( 'none' !== $change && 'cheaper' !== $change ) {
			return new Assessment( 'dearer' === $change ? GroupState::Changed : GroupState::Blocked, Rejection::because( 'quote_changed', '', $offer ), $offer );
		}

		foreach ( $group->paths as $key => $path ) {
			if ( ! GroupWriter::fits( $cart->cart_contents[ $key ], $offer, $path ) ) {
				return new Assessment( GroupState::Blocked, Rejection::because( 'linked_item', $path, $offer ), $offer );
			}
		}

		$is_repacked = $this->adopt( $cart, $group, $offer );

		if ( 'cheaper' === $change && 'store-api' !== $cart->cart_context ) {
			/* translators: %s: name of a product. */
			wc_add_notice( esc_html( sprintf( __( 'The price of "%s" in your cart has gone down.', 'casoware-custom-choices' ), $cart->cart_contents[ $group->host_key ]['data']->get_name() ) ), 'notice' );
		}

		return new Assessment( GroupState::Ok, null, $offer, 'cheaper' === $change, is_repacked: $is_repacked );
	}

	/**
	 * Keep the newer revision, amounts, packages and look. The version stays, because the shopper changed nothing.
	 *
	 * @return bool Whether it is packed in another way than before.
	 */
	private function adopt( WC_Cart $cart, Group $group, Offer $offer ): bool {
		$plan = $offer->plan;

		// Without any definition in force there is no revision to name; the build is still the one that was accepted.
		if ( null === $plan || '' === $plan->revisions ) {
			return false;
		}

		$selection = $plan->selection->canonical_json();
		$record    = $plan->record();
		$packing   = $plan->packing();
		$items     = $plan->items();
		$packed    = $cart->cart_contents[ $group->host_key ][ CartRows::KEY ]['packing'] ?? null;

		if ( $selection !== $group->selection || $record !== $group->record || $packing !== $packed || $items !== $group->items ) {
			$this->writer->restate( $cart, $group, $record['amounts'], $plan->prices->decimals, compact( 'selection', 'record', 'items' ) + ( $packing === $packed ? array() : compact( 'packing' ) ) );
		}

		return $packing !== $packed;
	}

	/**
	 * Why the cart may not be paid for.
	 *
	 * @return list<Denial>
	 */
	private function refusals( WC_Cart $cart ): array {
		$refusals = array();

		foreach ( $this->groups( $cart ) as $group ) {
			$reason = $group->assessment?->reason;

			if ( null !== $reason ) {
				$row        = $cart->cart_contents[ $group->host_key ?? array_key_first( $group->paths ) ];
				$refusals[] = Denial::because( $reason->code(), self::name( $row, $group->assessment->explanation() ), $reason->http_status(), $reason->details() );
			}
		}

		$alone = array_filter( $cart->cart_contents, static fn( array $row ): bool => null === CartRows::group_of( $row ) );

		foreach ( $this->guard->refuse_rows( $alone ) as $key => $refusal ) {
			$refusals[] = Denial::because( substr( $refusal->getErrorCode(), strlen( Denial::PREFIX ) ), self::name( $alone[ $key ], $refusal->getMessage() ), $refusal->getCode() );
		}

		return $refusals;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function name( array $row, string $text ): string {
		/* translators: 1: name of a product, 2: what is wrong with it. */
		return sprintf( __( '"%1$s": %2$s', 'casoware-custom-choices' ), $row['data']->get_name(), $text );
	}
}
