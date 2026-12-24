<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** The screen for staff, and what two of them can do at the same moment. */
final class LibraryPageTest extends HttpTestCase {
	private const PAGE = '/wp-admin/admin.php?page=casoware-custom-choices';

	private const ROUTES = '/wp-json/casoware-custom-choices/v1/definitions';

	public function test_only_staff_get_the_screen_and_the_routes(): void {
		$guest = $this->shopper();
		$this->assertSame( 302, $guest->get( self::PAGE )->status );
		$this->assertSame( 401, $guest->get( self::ROUTES )->status );

		$customer = $this->shopper();
		$customer->log_in( 'customer' );
		$this->assertStringNotContainsString( 'cwchoice-editor', $customer->get( self::PAGE )->body );

		$manager = $this->shopper();
		$nonce   = $this->nonce( $manager, 'manager' );
		$this->assertStringNotContainsString( 'build/editor.js', $manager->get( '/wp-admin/admin.php?page=wc-settings' )->body );

		// Without the nonce a cookie proves nothing: another site can send it as well.
		$this->assertSame( 401, $manager->get( self::ROUTES )->status );
		$this->assertSame( 403, $manager->get( self::ROUTES, array( 'X-WP-Nonce' => 'wrong' ) )->status );

		$answer = $manager->get( self::ROUTES, array( 'X-WP-Nonce' => $nonce ) );
		$this->assertSame( 200, $answer->status );
		$this->assertStringContainsString( 'no-store', $answer->headers['cache-control'] );
	}

	public function test_two_people_never_overwrite_each_other(): void {
		$staff = array();

		foreach ( array( 'manager', 'admin' ) as $login ) {
			$browser = $this->shopper();
			$staff[] = array( $browser, $this->nonce( $browser, $login ) );
		}

		$stored = DefinitionStore::open()->create( 'Cable', DefinitionStore::fixture( 'cable@7' ) );
		$lock   = $stored->lock_version;

		foreach ( array(
			array( 'PUT', '', array( 'title' => 'Mine' ) ),
			array( 'POST', '/publish', array( 'expectedRevision' => null ) ),
			array( 'POST', '/publish', array( 'expectedRevision' => 7 ) ),
			array( 'POST', '/status', array( 'to' => 'paused' ) ),
		) as list( $method, $path, $body ) ) {
			$body    += array(
				'lockVersion' => $lock,
				'document'    => $stored->draft,
			);
			$answers  = Shopper::parallel(
				array_map(
					static fn( array $one ): array => $one[0]->request(
						$method,
						self::ROUTES . "/cable$path",
						(string) wp_json_encode( $body ),
						array(
							'X-WP-Nonce'   => $one[1],
							'Content-Type' => 'application/json',
						)
					),
					$staff
				)
			);
			$statuses = array_map( static fn( Response $answer ): int => $answer->status, $answers );
			sort( $statuses );
			$this->assertSame( array( 200, 409 ), $statuses, "$method $path: {$answers[0]->body} {$answers[1]->body}" );

			$winner = Json::decode( $answers[ 200 === $answers[0]->status ? 0 : 1 ]->body, null, 32 );
			$loser  = Json::decode( $answers[ 200 === $answers[0]->status ? 1 : 0 ]->body, null, 32 );
			$this->assertSame( array( ++$lock, 'stale_revision' ), array( $winner->lockVersion, $loser->issues[0]->error ) );
		}

		$this->assertSame( 8, DefinitionStore::open()->find( 'cable' )->published_revision );
	}

	public function test_of_two_new_parts_with_one_sku_only_one_is_created(): void {
		$browser = $this->shopper();
		$headers = array(
			'X-WP-Nonce'   => $this->nonce( $browser, 'manager' ),
			'Content-Type' => 'application/json',
		);

		foreach ( range( 1, 5 ) as $round ) {
			$body     = array(
				'kind'  => 'part',
				'name'  => 'Woven sleeve',
				'sku'   => "WOVEN-$round",
				'price' => '4.50',
			);
			$body     = (string) wp_json_encode( $body );
			$answers  = Shopper::parallel( array_map( static fn(): array => $browser->request( 'POST', '/wp-json/casoware-custom-choices/v1/products', $body, $headers ), range( 1, 3 ) ) );
			$statuses = array_map( static fn( Response $answer ): int => $answer->status, $answers );
			sort( $statuses );
			$this->assertSame( array( 201, 409, 409 ), $statuses, implode( "\n", array_column( $answers, 'body' ) ) );

			$refused = array_filter( $answers, static fn( Response $answer ): bool => 409 === $answer->status );
			$this->assertSame( 'sku', Json::decode( reset( $refused )->body, null, 8 )->issues[0]->path );
			$this->assertCount( 1, $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( "SELECT p.ID FROM {$GLOBALS['wpdb']->posts} p JOIN {$GLOBALS['wpdb']->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = '_sku' AND m.meta_value = %s", "WOVEN-$round" ) ) );
		}
	}

	/** Log in and take the nonce from the screen, as the script does. */
	private function nonce( Shopper $browser, string $login ): string {
		$browser->log_in( $login );
		$page = $browser->get( self::PAGE )->body;
		$this->assertStringContainsString( '<div id="cwchoice-editor"></div>', $page );
		$this->assertStringContainsString( 'build/editor.js', $page );
		$this->assertSame( 1, preg_match( '/window\.cwchoiceEditor = (\{.*\});/', $page, $found ) );
		$settings = Json::decode( $found[1], null, 8 );
		$this->assertSame( array( 2, '$', 'customer' ), array( $settings->decimals, $settings->currency->symbol, array_column( $settings->roles, 'slug', 'slug' )['customer'] ) );

		return $settings->nonce;
	}
}
