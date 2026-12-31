<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use Casoware\CustomChoices\Cart\Operations;
use Casoware\CustomChoices\Quote\QuoteLimit;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storefront\Fields\NumberFormat;

/**
 * The form without JavaScript, in two steps: the first POST keeps the input and shows its price, the second one
 * confirms that price. Both end with a redirect, so a reload repeats nothing.
 *
 * phpcs:disable WordPress.Security.NonceVerification -- The first step changes nothing but the visitor's own session.
 * The second one needs the token that is in that session.
 */
final readonly class FormHandler {
	public const REVIEW = 'cwchoice_review';
	public const EDIT   = 'cwchoice_edit';

	/** Field of a form that the merchant placed by hand. The shopper stays on its page. */
	public const PLACED = 'cwchoice_placed';

	/** Field with the paths of the questions that the form has. The script keeps it up to date. */
	public const SHOWN = 'cwchoice_shown';

	public function __construct(
		private QuoteService $quotes,
		private QuoteLimit $limit,
		private Operations $operations,
		private Reviews $reviews,
	) {}

	public function register(): void {
		// WooCommerce handles its form at 20 and would add the host as well.
		add_action( 'wp_loaded', array( $this, 'handle' ), 15 );
	}

	public function handle(): void {
		if ( ! is_array( $_POST['cwchoice'] ?? null ) || isset( $_GET['wc-ajax'] ) || null === WC()->cart ) {
			return;
		}

		unset( $_POST['add-to-cart'], $_GET['add-to-cart'], $_REQUEST['add-to-cart'] );
		wc_nocache_headers();

		// Without its cookie, the session of a new visitor is not stored.
		do_action( 'woocommerce_set_cart_cookies', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WooCommerce listens.

		wp_safe_redirect( $this->process( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The evaluation refuses whatever is not a selection.
		exit;
	}

	/**
	 * The choices of the fields, with the variation that they mean: without JavaScript nothing fills in its ID.
	 *
	 * @param array<mixed> $fields Without slashes.
	 */
	public function read( array $fields ): Submission {
		$submission = Submission::from_fields( $fields, NumberFormat::of_shop() );
		$variation  = null === $submission->variation_id() && array() !== $submission->attributes() ? $this->quotes->variation( $submission->host_id(), $submission->attributes() ) : null;

		return null === $variation ? $submission : $submission->with_variation( $variation );
	}

	/**
	 * @param array<mixed> $fields Without slashes.
	 * @return string Where the shopper goes next.
	 */
	private function process( array $fields ): string {
		$submission  = $this->read( $fields );
		$review      = $this->reviews->find( self::text( $fields, self::REVIEW ) );
		$fingerprint = self::text( $fields, 'cwchoice_quote' );
		$group       = null === $review ? self::text( $fields, 'cwchoice_group' ) : (string) $review['group'];
		$group       = '' === $group ? null : $group;
		$version     = $review['version'] ?? (int) self::text( $fields, 'cwchoice_version' );
		$messages    = array();
		$request     = null;

		if ( ! wc_get_product( $submission->host_id() ) ) {
			wc_add_notice( esc_html( implode( ' ', Rejection::because( 'malformed_input' )->messages() ) ), 'error' );
			return wc_get_page_permalink( 'shop' );
		}

		if ( null !== $review && '' !== $fingerprint ) {
			$outcome = $this->operations->run(
				array(
					'op'               => null === $group ? 'add' : 'replace',
					'requestId'        => $review['request'],
					'selection'        => $submission->json(),
					'quoteFingerprint' => $fingerprint,
				) + ( null === $group ? array() : array(
					'groupId'      => $group,
					'groupVersion' => $version,
				) )
			);

			if ( $outcome->is_done() ) {
				return self::finish( $submission, null !== $group, self::page( $submission, $fields ) );
			}

			$messages = $outcome->rejection->messages();
			$request  = $outcome->is_undecided() ? $review['request'] : null;

			// The shopper reads what has happened. The next confirmation is about the cart as it is now.
			if ( null !== $group && 'cart_conflict' === $outcome->rejection->code() ) {
				$version = $this->operations->version_of( $group ) ?? $version;
			}
		} else {
			if ( null === $review && '' !== $fingerprint ) {
				$messages = array( __( 'This page was open for too long. Please check the price and confirm it again.', 'casoware-custom-choices' ) );
			}

			try {
				$this->limit->take( 'quote' );
			} catch ( Rejection $refusal ) {
				$messages = $refusal->messages();
			}
		}

		$token = $this->reviews->keep( $submission, $group, $version, $messages, $request, $review['again'] ?? '', shown: self::shown( $fields ) );

		return add_query_arg( self::REVIEW, $token, self::page( $submission, $fields ) ) . '#' . FormView::id( $submission->host_id(), 'messages' );
	}

	/** As after an add of WooCommerce itself. An edit started in the cart and ends there. */
	private static function finish( Submission $submission, bool $is_edit, string $page ): string {
		if ( $is_edit ) {
			wc_add_notice( esc_html__( 'Your cart was updated.', 'casoware-custom-choices' ) );
			return wc_get_cart_url();
		}

		wc_add_to_cart_message( array( $submission->host_id() => (int) $submission->quantity() ), true );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The filter of WooCommerce for the same moment.
		$url = apply_filters( 'woocommerce_add_to_cart_redirect', false, wc_get_product( $submission->host_id() ) );

		if ( is_string( $url ) && strlen( $url ) > 0 ) {
			return $url;
		}

		return 'yes' === get_option( 'woocommerce_cart_redirect_after_add' ) ? wc_get_cart_url() : $page;
	}

	/**
	 * The page with the form.
	 *
	 * @param array<mixed> $fields
	 */
	private static function page( Submission $submission, array $fields ): string {
		return '1' === self::text( $fields, self::PLACED ) ? remove_query_arg( array( self::REVIEW, self::EDIT ) ) : (string) get_permalink( $submission->host_id() );
	}

	/**
	 * The questions that were in the form when it was sent, see Defaults.
	 *
	 * @param array<mixed> $fields Without slashes.
	 * @return list<string>|null Their paths. Null when the form does not say so.
	 */
	public static function shown( array $fields ): ?array {
		return isset( $fields[ self::SHOWN ] ) ? array_values( array_filter( explode( ' ', self::text( $fields, self::SHOWN ) ) ) ) : null;
	}

	/**
	 * @param array<mixed> $fields
	 */
	private static function text( array $fields, string $name ): string {
		return is_string( $fields[ $name ] ?? null ) ? sanitize_text_field( $fields[ $name ] ) : '';
	}
}
