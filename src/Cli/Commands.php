<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use WP_CLI;

/**
 * The commands under `wp casoware-custom-choices`. They are thin: whatever they do, a screen or the shop does with the
 * same service. See Runner for the answers and exit codes.
 */
final readonly class Commands {
	private const GROUP = 'casoware-custom-choices';

	public function __construct(
		private DefinitionCommands $definitions,
		private TransferCommands $transfer,
		private PolicyCommands $policy,
		private IndexCommands $index,
		private SupportCommands $support,
	) {}

	public function register(): void {
		foreach ( array(
			'validate'        => array( $this->definitions, 'validate' ),
			'explain'         => array( $this->definitions, 'explain' ),
			'simulate'        => array( $this->definitions, 'simulate' ),
			'export'          => array( $this->transfer, 'export' ),
			'import'          => array( $this->transfer, 'import' ),
			'publish'         => array( $this->definitions, 'publish' ),
			'rollback'        => array( $this->transfer, 'rollback' ),
			'index status'    => array( $this->index, 'status' ),
			'index rebuild'   => array( $this->index, 'rebuild' ),
			'inspect-order'   => array( $this->support, 'inspect_order' ),
			'policy report'   => array( $this->policy, 'report' ),
			'policy lockdown' => array( $this->policy, 'lockdown' ),
			'policy restore'  => array( $this->policy, 'restore' ),
			'doctor'          => array( $this->support, 'doctor' ),
		) as $name => $command ) {
			WP_CLI::add_command( self::GROUP . " $name", $command );
		}
	}
}
