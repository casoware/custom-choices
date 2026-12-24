<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Refund\Choice;
use Casoware\CustomChoices\Refund\Problem;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\RefundRefused;
use Casoware\CustomChoices\Refund\Way;

/**
 * Answers the refund panel of the order screen: `form`, `preview` and `confirm`. Only a confirmation changes something,
 * and it has to name the preview that staff saw.
 *
 * An answer is `html` for the panel, or `error` with a text. Of a confirmation that came too late, `html` is the form
 * with what is left now.
 */
final readonly class RefundActions {
	public const ACTION = 'cwchoice_refund';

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
		$receipt    = $this->planner->create( $order_id, $choice, self::text( 'version' ), $request, $at_gateway, sanitize_text_field( self::text( 'reason' ) ) );
		$schedule   = $this->planner->accounts( $this->planner->order( $order_id ) )[ $choice->group ]->schedule ?? null;

		return null === $schedule ? RefundRefused::because( Problem::Unavailable ) : RefundPanel::receipt( $receipt, $schedule );
	}

	/**
	 * @return array{error: string, html?: string}
	 */
	private function refusal( int $order_id, RefundRefused $refused ): array {
		try {
			$accounts = $this->planner->accounts( $this->planner->order( $order_id ) );
		} catch ( RefundRefused ) {
			$accounts = array();
		}

		$account = $accounts[ self::text( 'group' ) ] ?? null;
		$answer  = array( 'error' => RefundText::problem( $refused, null === $account ? array() : RefundPanel::names( $account ) ) );

		return $answer + ( null !== $account && Problem::Changed === $refused->problem ? array( 'html' => RefundPanel::form( $accounts, $account->group ) ) : array() );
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
