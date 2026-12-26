<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Refund\Account;
use Casoware\CustomChoices\Refund\Choice;
use Casoware\CustomChoices\Refund\Problem;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\RefundRefused;
use Casoware\CustomChoices\Refund\Restock;
use Casoware\CustomChoices\Refund\Verdict;
use Casoware\CustomChoices\Refund\Way;

/**
 * Answers the refund panel of the order screen: `form`, `preview`, `confirm` and `settle`. A confirmation has to name the
 * preview that staff saw. `settle` says what became of a refund that was interrupted. The other two change nothing.
 *
 * An answer is `html` for the panel, or `error` with a text. With both, `html` is the form as it is now: what is left
 * after a confirmation that came too late, or the refund that has to be settled first.
 */
final readonly class RefundActions {
	public const ACTION = 'cwchoice_refund';

	/** After these the form shows something else than before. */
	private const NEWS = array( Problem::Changed, Problem::Lost, Problem::Unsettled, Problem::Settled, Problem::NoRoom );

	public function __construct( private RefundPlanner $planner ) {}

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( $this, 'answer' ) );
	}

	public static function nonce( int $order_id ): string {
		return self::ACTION . "-$order_id";
	}

	public function answer(): void {
		$order_id = absint( self::text( 'order' ) );

		check_ajax_referer( self::nonce( $order_id ) );

		if ( ! RefundPlanner::may_refund() ) {
			wp_die( -1, 403 );
		}

		try {
			$html = match ( self::text( 'do' ) ) {
				'preview' => $this->preview( $order_id ),
				'confirm' => $this->confirm( $order_id ),
				'settle'  => $this->settle( $order_id ),
				default   => $this->form( $order_id ),
			};
		} catch ( RefundRefused $refused ) {
			wp_send_json( $this->refusal( $order_id, $refused ) );
		}

		wp_send_json( array( 'html' => $html ) );
	}

	/**
	 * @throws RefundRefused When the order has no configured products any more.
	 */
	private function form( int $order_id ): string {
		$accounts = $this->planner->accounts( $this->planner->order( $order_id ) );

		return array() === $accounts ? RefundRefused::because( Problem::Unavailable ) : RefundPanel::form( $accounts, self::text( 'group' ) );
	}

	/**
	 * @throws RefundRefused When it cannot be refunded like this.
	 */
	private function preview( int $order_id ): string {
		$order = $this->planner->order( $order_id );

		return RefundPanel::preview( $order, $this->planner->preview( $order, self::choice() ) );
	}

	/**
	 * @throws RefundRefused When nothing was refunded.
	 */
	private function confirm( int $order_id ): string {
		$request = self::text( 'request' );

		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/D', $request ) ) {
			RefundRefused::because( Problem::Unavailable );
		}

		$choice     = self::choice();
		$at_gateway = '1' === self::text( 'gateway' );
		// Before the refund: afterwards, somebody can have deleted the lines or the order.
		$order    = $this->planner->order( $order_id );
		$schedule = $this->planner->accounts( $order )[ $choice->group ]->schedule ?? null;
		$receipt  = $this->planner->create( $order_id, $choice, self::text( 'version' ), $request, $at_gateway, sanitize_text_field( self::text( 'reason' ) ) );

		if ( ! $receipt->is_stocked ) {
			$order->add_order_note( RefundText::unstocked(), 0, true );
		}

		return RefundPanel::receipt( $receipt, null === $schedule ? RefundText::refunded( $receipt->refund_id ) : RefundText::money( $receipt->gross, $schedule ) );
	}

	/**
	 * @throws RefundRefused When nothing was changed.
	 */
	private function settle( int $order_id ): string {
		$order   = $this->planner->order( $order_id );
		$verdict = Verdict::tryFrom( self::text( 'verdict' ) ) ?? RefundRefused::because( Problem::Unavailable );
		$account = $this->planner->accounts( $order )[ self::text( 'group' ) ] ?? RefundRefused::because( Problem::Settled );
		$attempt = array_column( $account->attempts, null, 'id' )[ self::text( 'attempt' ) ] ?? RefundRefused::because( Problem::Settled );
		$receipt = $this->planner->settle( $order_id, $attempt->id, $verdict );
		$text    = RefundText::verdict( $verdict, $attempt, $account, $receipt->refund_id ?? 0 );
		$is_ok   = $receipt->is_stocked ?? true;

		if ( Verdict::NotPaid === $verdict ) {
			$text = self::with_stock( $text, $this->planner->accounts( $this->planner->order( $order_id ) )[ $account->group ] ?? null );
		}

		$order->add_order_note( $is_ok ? $text : $text . ' ' . RefundText::unstocked(), 0, true );

		return RefundPanel::settled( $text, $is_ok );
	}

	/**
	 * @return array{error: string, html?: string}
	 */
	private function refusal( int $order_id, RefundRefused $refused ): array {
		$order    = null;
		$accounts = array();

		try {
			$order    = $this->planner->order( $order_id );
			$accounts = $this->planner->accounts( $order );
		} catch ( RefundRefused ) {
			$order = null;
		}

		$account = $accounts[ self::text( 'group' ) ] ?? null;
		$answer  = array( 'error' => RefundText::problem( $refused, null === $account ? array() : $account->names() ) );

		if ( Problem::Failed === $refused->problem ) {
			$answer['error'] = self::with_stock( $answer['error'], $account );
		}

		if ( null === $order || null === $account || ! in_array( $refused->problem, self::NEWS, true ) ) {
			return $answer;
		}

		if ( Problem::Lost === $refused->problem && array() !== $account->attempts ) {
			$attempt = $account->attempts[ array_key_last( $account->attempts ) ];

			if ( $attempt->is_paid ) {
				$answer['error'] = __( 'The payment provider returned the money, but the refund is not complete in the shop. Do not refund it again. Choose "Complete the refund" below.', 'casoware-custom-choices' );
			}

			$order->add_order_note( RefundText::attempt( $attempt, $order ) . ' ' . __( 'Open "Refund configured product" to settle it.', 'casoware-custom-choices' ), 0, true );
		}

		return $answer + array( 'html' => RefundPanel::form( $accounts, $account->group ) );
	}

	/** Names the units that are in stock although no refund returned them. */
	private static function with_stock( string $text, ?Account $account ): string {
		return null === $account ? $text : trim( $text . ' ' . RefundText::in_stock( Restock::free( $account ), $account ) );
	}

	/**
	 * @throws RefundRefused When the client sent something else than the panel does.
	 */
	private static function choice(): Choice {
		$way   = Way::tryFrom( self::text( 'way' ) ) ?? RefundRefused::because( Problem::Unavailable );
		$units = json_decode( self::text( 'units' ), true );
		$units = is_array( $units ) ? $units : array();

		foreach ( $units as $path => $count ) {
			if ( ! is_int( $count ) ) {
				RefundRefused::because( Problem::Units, (string) $path );
			}
		}

		return new Choice( self::text( 'group' ), $way, $units, wc_format_decimal( self::text( 'amount' ) ), '1' === self::text( 'restock' ) );
	}

	private static function text( string $name ): string {
		$value = $_POST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Verified in answer(); each use checks the value.

		return is_string( $value ) ? wp_unslash( $value ) : '';
	}
}
