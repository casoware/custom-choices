<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use Casoware\CustomChoices\Catalog\Lockdown;
use Casoware\CustomChoices\Catalog\LockdownStep;
use Casoware\CustomChoices\Diagnostics\ShutdownReport;
use Casoware\CustomChoices\Storage\Database;
use Closure;

/** Commands for the time when the plugin does not run. */
final readonly class PolicyCommands {
	private Lockdown $lockdown;

	public function __construct( private Database $database ) {
		$this->lockdown = new Lockdown( $database );
	}

	/**
	 * Say what happens in the shop when the plugin is deactivated now.
	 *
	 * Nothing is changed.
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function report( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				Input::read( $arguments, $options );
				$report = ShutdownReport::make( $this->database );

				return array(
					'open'        => $report->products->open,
					'locked'      => $report->products->locked,
					'definitions' => $report->definitions,
					'openCarts'   => $report->carts,
					// The first ones.
					'products'    => array_map( get_object_vars( ... ), $report->products->products ),
				);
			}
		);
	}

	/**
	 * Take every product off sale that is not sold on its own, before the plugin is deactivated.
	 *
	 * A product becomes a draft, a variation is disabled, and each remembers its status. Configured products that need
	 * one of them cannot be bought from then on. Needs --user with the right to manage choices and to publish and edit
	 * all products.
	 *
	 * ## EXAMPLES
	 *
	 *     wp casoware-custom-choices policy lockdown --user=admin && wp plugin deactivate casoware-custom-choices
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function lockdown( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$done = $this->change( $arguments, $options, $this->lockdown->lock( ... ) );

				return array(
					'locked' => $done->changed,
					'open'   => $done->left,
				);
			}
		);
	}

	/**
	 * Give every product that a lockdown took off sale the status back that it had.
	 *
	 * "kept" has the products that somebody has given another status since; they stay as they are. Needs the same user
	 * as the lockdown.
	 *
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 */
	public function restore( array $arguments, array $options ): void {
		Runner::run(
			function () use ( $arguments, $options ): array {
				$done = $this->change( $arguments, $options, $this->lockdown->restore( ... ) );

				return array(
					'restored' => $done->changed,
					'locked'   => $done->left,
					'kept'     => $done->kept,
				);
			}
		);
	}

	/**
	 * @param array<array-key, mixed> $arguments
	 * @param array<array-key, mixed> $options
	 * @param Closure(): LockdownStep $part
	 */
	private function change( array $arguments, array $options, Closure $part ): LockdownStep {
		Input::read( $arguments, $options );
		Stop::unless( Lockdown::is_allowed() );
		$done = $part();
		$step = $done;

		while ( $step->left > 0 && $step->has_progress() ) {
			Runner::progress( $done->changed, $done->changed + $done->left );
			$step = $part();
			$done = $done->and( $step );
		}

		return $done->left > 0 ? throw new Stop( Stop::CONFLICT, 'changed_meanwhile', "Somebody else is changing these products, and $done->left are left. Run the command again." ) : $done; // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Printed as JSON.
	}
}
