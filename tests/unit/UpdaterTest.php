<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Updater\GitHubReleaseUpdater;
use PHPUnit\Framework\TestCase;

/**
 * The updater hands WordPress a package to install, so what it accepts is fixed here.
 */
final class UpdaterTest extends TestCase {
	private const PLUGIN = 'casoware-custom-choices/casoware-custom-choices.php';

	private const HEADERS = array( 'UpdateURI' => 'https://github.com/casoware/custom-choices' );

	private const DOWNLOADS = 'https://github.com/casoware/custom-choices/releases/download/v0.2.0/';

	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/Stubs/wordpress.php';
	}

	protected function setUp(): void {
		$GLOBALS['cwchoice_test_transients'] = array();
		$GLOBALS['cwchoice_test_requests']   = array();
	}

	public function test_it_offers_only_the_release_asset_of_this_plugin(): void {
		$GLOBALS['cwchoice_test_response'] = array(
			'code' => 200,
			'body' => (string) json_encode(
				array(
					'tag_name' => 'v0.2.0',
					'html_url' => 'https://github.com/casoware/custom-choices/releases/tag/v0.2.0',
					'assets'   => array(
						array(
							'name'                 => 'other.zip',
							'browser_download_url' => self::DOWNLOADS . 'other.zip',
						),
						array(
							'name'                 => 'casoware-custom-choices.zip',
							'browser_download_url' => self::DOWNLOADS . 'casoware-custom-choices.zip',
						),
					),
				)
			),
		);

		$update = GitHubReleaseUpdater::filter_update( false, self::HEADERS, self::PLUGIN, array() );

		$this->assertIsArray( $update );
		$this->assertSame( '0.2.0', $update['version'] );
		$this->assertSame( self::DOWNLOADS . 'casoware-custom-choices.zip', $update['package'] );
	}

	public function test_it_is_silent_while_the_repository_has_no_public_release(): void {
		$GLOBALS['cwchoice_test_response'] = array(
			'code' => 404,
			'body' => '',
		);

		$this->assertFalse( GitHubReleaseUpdater::filter_update( false, self::HEADERS, self::PLUGIN, array() ) );
	}

	public function test_it_leaves_other_plugins_alone(): void {
		$existing = array( 'version' => '9.9.9' );

		$this->assertSame( $existing, GitHubReleaseUpdater::filter_update( $existing, self::HEADERS, 'other/other.php', array() ) );
		$this->assertSame( array(), $GLOBALS['cwchoice_test_requests'] );
	}
}
