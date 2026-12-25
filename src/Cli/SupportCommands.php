<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use Casoware\CustomChoices\Diagnostics\Finding;
use Casoware\CustomChoices\Diagnostics\Health;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Order\Snapshot;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Closure;
use WC_Order;

/** Commands for whoever looks for the cause of something. */
final readonly class SupportCommands {
	/**
	 * @param Closure(): Health $health
	 */
	public function __construct(
		private SnapshotRepository $snapshots,
		private Closure $health,
	) {}

	/**
	 * Show what an order says about its configured products.
	 *
	 * Nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * [<order>]
	 * : Required. ID of the order.
	 *
	 * [--redacted]
	 * : Without anything that the customer entered, and without the customer. That is fit to be sent to somebody. All
	 * answers need --user with the right to see the orders of everybody.
	 *
	 * [--<field>=<value>]
	 * : Refused.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices inspect-order 1234 --redacted
	 *
	 * @subcommand inspect-order
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function inspect_order( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$input       = Input::read( $arguments, $options, array( 'order' ), array( 'redacted' ) );
				$is_redacted = $input->flag( 'redacted' );
				Stop::unless( $is_redacted || SnapshotRepository::is_staff() );

				$id    = Input::whole( $input->argument( 0, 'order' ), '<order>', 1 );
				$order = wc_get_order( $id );

				if ( ! $order instanceof WC_Order ) {
					throw new Stop( Stop::INVALID, 'unknown_order', "There is no order $id." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
				}

				$items  = $this->snapshots->items( $order );
				$groups = array();

				foreach ( $this->snapshots->all( $order ) + array_fill_keys( array_keys( $items ), null ) as $group => $snapshot ) {
					$groups[] = array(
						'group'    => $group,
						'readable' => null !== $snapshot,
						'items'    => array_map(
							static fn( object $item ): array => array(
								'item'      => $item->get_id(),
								'product'   => $item->get_product_id(),
								'variation' => $item->get_variation_id(),
								'quantity'  => $item->get_quantity(),
								'version'   => ItemMeta::of( $item )?->revision,
							),
							$items[ $group ] ?? array()
						),
						'snapshot' => null === $snapshot || ! $is_redacted ? $snapshot?->data : self::redacted( $snapshot ),
					);
				}

				return array(
					'order'    => $order->get_id(),
					'status'   => $order->get_status(),
					'currency' => $order->get_currency(),
					'redacted' => $is_redacted,
					'groups'   => $groups,
				);
			}
		);
	}

	/**
	 * Check whether the plugin can do its work.
	 *
	 * The same checks are on the Site Health screen. Ends with 1 when any of them is critical. Nothing is changed.
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function doctor( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				Input::read( $arguments, $options );
				$health   = ( $this->health )();
				$findings = array_map( $health->check( ... ), Health::names() );
				$answer   = array(
					'versions' => array(
						'plugin'      => CWCHOICE_VERSION,
						'wordpress'   => get_bloginfo( 'version' ),
						'woocommerce' => WC()->version,
						'php'         => PHP_VERSION,
					),
					'checks'   => array_map( static fn( Finding $finding ): array => $finding->to_array(), $findings ),
				);

				return in_array( Finding::CRITICAL, array_column( $findings, 'status' ), true ) ? throw new Stop( Stop::FAILURE, 'unhealthy', 'Something needs to be repaired.', $answer ) : $answer; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
			}
		);
	}

	/**
	 * Which questions were answered, but not how.
	 *
	 * @return array<string, mixed>
	 */
	private static function redacted( Snapshot $snapshot ): array {
		$answers = array_map( static fn( array $answer ): array => array_intersect_key( $answer, array_flip( array( 'path', 'node', 'type', 'outcome', 'private', 'erased' ) ) ), $snapshot->answers() );

		return array(
			'answers'    => $answers,
			'definition' => $snapshot->data['selection']['definitionRevision'] ?? null,
		) + array_diff_key( $snapshot->data, array_flip( array( 'selection', 'planFingerprint', 'quoteFingerprint', 'priceList' ) ) );
	}
}
