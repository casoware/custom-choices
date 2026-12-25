<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Diagnostics;

use Casoware\CustomChoices\Naming;
use Closure;

/** The checks on the Site Health screen of WordPress. */
final readonly class SiteHealth {
	private const PREFIX = 'cwchoice_';

	/** WordPress asks for a slow check in a request of its own, with this in front of its name and with hyphens. */
	private const AJAX = 'wp_ajax_health-check-cwchoice-';

	/**
	 * @param Closure(): Health $health Made only when somebody asks.
	 */
	public function __construct( private Closure $health ) {}

	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add' ) );

		foreach ( Health::SLOW as $name ) {
			add_action(
				self::AJAX . $name,
				function () use ( $name ): void {
					check_ajax_referer( 'health-check-site-status' );

					if ( ! current_user_can( 'view_site_health_checks' ) ) {
						wp_send_json_error( null, 403 );
					}

					wp_send_json_success( $this->result( $name ) );
				}
			);
		}
	}

	public function add( mixed $tests ): mixed {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}

		foreach ( Health::names() as $name ) {
			$check = fn(): array => $this->result( $name );
			$test  = array( 'label' => __( 'Configured products', 'casoware-custom-choices' ) );

			if ( in_array( $name, Health::SLOW, true ) ) {
				$tests['async'][ self::PREFIX . $name ] = $test + array(
					'test'              => self::PREFIX . $name,
					'async_direct_test' => $check,
				);
			} else {
				$tests['direct'][ self::PREFIX . $name ] = $test + array( 'test' => $check );
			}
		}

		return $tests;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function result( string $name ): array {
		$finding = ( $this->health )()->check( $name );
		$details = array() === $finding->details ? '' : '<p><code>' . implode( '</code>, <code>', array_map( self::detail( ... ), array_slice( $finding->details, 0, 20 ) ) ) . '</code></p>';

		return array(
			'label'       => $finding->title,
			'status'      => $finding->status,
			'badge'       => array(
				'label' => __( 'Custom Choices', 'casoware-custom-choices' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $finding->text ) . '</p>' . $details,
			'actions'     => '',
			'test'        => self::PREFIX . $name,
		);
	}

	/** An ID of a product stays, a definition with a made-up ID has its title here. Escaped. */
	private static function detail( string $detail ): string {
		return esc_html( Naming::is_made_up( $detail ) ? Naming::definition_of( $detail ) : $detail );
	}
}
