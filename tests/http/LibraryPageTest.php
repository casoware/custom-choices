<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Admin\ImportForm;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** The screen for staff, and what two of them can do at the same moment. */
final class LibraryPageTest extends HttpTestCase {
	private const PAGE = '/wp-admin/admin.php?page=casoware-custom-choices';

	private const IMPORT = '/wp-admin/admin.php?page=casoware-custom-choices-import';

	private const ROUTES = '/wp-json/casoware-custom-choices/v1/definitions';

	public function test_only_staff_get_the_screen_and_the_routes(): void {
		$guest = $this->shopper();
		$this->assertSame( 302, $guest->get( self::PAGE )->status );
		$this->assertSame( 401, $guest->get( self::ROUTES )->status );

		$customer = $this->shopper();
		$customer->log_in( 'customer' );
		$this->assertStringNotContainsString( 'cwchoice-editor', $customer->get( self::PAGE )->body );

		$this->assertSame( 403, $customer->get( self::IMPORT )->status );

		$manager = $this->shopper();
		$nonce   = $this->nonce( $manager, 'manager' );
		$this->assertSame( 200, $manager->get( self::IMPORT )->status );
		$this->assertStringNotContainsString( 'build/editor.js', $manager->get( '/wp-admin/admin.php?page=wc-settings' )->body );

		// Without the nonce a cookie proves nothing: another site can send it as well.
		$this->assertSame( 401, $manager->get( self::ROUTES )->status );
		$this->assertSame( 403, $manager->get( self::ROUTES, array( 'X-WP-Nonce' => 'wrong' ) )->status );

		$answer = $manager->get( self::ROUTES, array( 'X-WP-Nonce' => $nonce ) );
		$this->assertSame( 200, $answer->status );
		$this->assertStringContainsString( 'no-store', $answer->headers['cache-control'] );
	}

	/** An editor works in the administration every day, and with everything but the shop. */
	public function test_an_editor_gets_neither_a_screen_nor_a_route(): void {
		wp_cache_flush();
		$this->assertIsInt(
			wp_insert_user(
				array(
					'user_login' => 'editor',
					'user_pass'  => 'editor',
					'user_email' => 'editor@shop.test',
					'role'       => 'editor',
				)
			)
		);
		$editor = $this->shopper();
		$editor->log_in( 'editor' );
		$home = $editor->get( '/wp-admin/edit.php' );
		$this->assertSame( 200, $home->status );
		$this->assertStringNotContainsString( 'page=casoware-custom-choices', $home->body );

		foreach ( array( self::PAGE, self::PAGE . '&definition=cable', self::IMPORT, self::IMPORT . '&host=850' ) as $path ) {
			$answer = $editor->get( $path );
			$this->assertSame( 403, $answer->status, $path );
			$this->assertStringNotContainsString( 'cwchoice-', $answer->body, $path );
		}

		$this->assertSame( 403, $editor->post( '/wp-admin/admin-post.php', array( 'action' => ImportForm::ACTION ) )->status );

		// With the nonce that every page of the administration has for its scripts.
		$this->assertSame( 1, preg_match( '/createNonceMiddleware\( "(\w+)" \)/', $editor->get( '/wp-admin/post-new.php' )->body, $nonce ) );

		foreach ( array( self::ROUTES, self::ROUTES . '/cable', '/wp-json/casoware-custom-choices/v1/products/search?search=lamp', '/wp-json/casoware-custom-choices/v1/products/601/usage' ) as $route ) {
			$answer = $editor->get( $route, array( 'X-WP-Nonce' => $nonce[1] ) );
			$this->assertSame( array( 403, 'cwchoice_forbidden' ), array( $answer->status, $answer->json()['code'] ), $route );
		}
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
		foreach ( range( 1, 5 ) as $round ) {
			$this->assert_one_part_of( array_fill( 0, 3, "WOVEN-$round" ) );
		}
	}

	/** The store takes these for one SKU: it ignores case and accents. */
	public function test_of_two_spellings_of_one_sku_only_one_is_created(): void {
		foreach ( range( 1, 5 ) as $round ) {
			$this->assert_one_part_of( array( "Fl\u{e9}x-$round", "FLEX-$round", "fl\u{c9}x-$round" ) );
		}
	}

	/** SKUs that are neighbors in the index, as in a series: the database locks the gap that they share. */
	public function test_new_parts_with_different_skus_are_all_created(): void {
		foreach ( range( 1, 5 ) as $round ) {
			$skus     = array( "PLUG-$round-A", "PLUG-$round-B", "PLUG-$round-C" );
			$answers  = $this->create_parts_at_once( $skus );
			$statuses = array_map( static fn( Response $answer ): int => $answer->status, $answers );
			$this->assertSame( array( 201, 201, 201 ), $statuses, implode( "\n", array_column( $answers, 'body' ) ) );

			foreach ( $skus as $sku ) {
				$this->assertCount( 1, $this->products_with_sku( $sku ), $sku );
			}
		}
	}

	/**
	 * @param list<string> $skus Spellings of one SKU, each asked for at the same moment.
	 */
	private function assert_one_part_of( array $skus ): void {
		$answers  = $this->create_parts_at_once( $skus );
		$statuses = array_map( static fn( Response $answer ): int => $answer->status, $answers );
		sort( $statuses );
		$this->assertSame( array( 201, 409, 409 ), $statuses, implode( "\n", array_column( $answers, 'body' ) ) );

		$refused = array_filter( $answers, static fn( Response $answer ): bool => 409 === $answer->status );
		$this->assertSame( 'sku', Json::decode( reset( $refused )->body, null, 8 )->issues[0]->path );
		$this->assertCount( 1, $this->products_with_sku( $skus[0] ) );
	}

	/**
	 * Ask for a part under each of these SKUs at the same moment.
	 *
	 * @param list<string> $skus
	 * @return list<Response>
	 */
	private function create_parts_at_once( array $skus ): array {
		$browser = $this->shopper();
		$headers = array(
			'X-WP-Nonce'   => $this->nonce( $browser, 'manager' ),
			'Content-Type' => 'application/json',
		);

		return Shopper::parallel(
			array_map(
				static function ( string $sku ) use ( $browser, $headers ): array {
					$body = array(
						'kind'  => 'part',
						'name'  => 'Woven sleeve',
						'sku'   => $sku,
						'price' => '4.50',
					);

					return $browser->request( 'POST', '/wp-json/casoware-custom-choices/v1/products', (string) wp_json_encode( $body ), $headers );
				},
				$skus
			)
		);
	}

	/**
	 * @return list<string> Their IDs.
	 */
	private function products_with_sku( string $sku ): array {
		return $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( "SELECT p.ID FROM {$GLOBALS['wpdb']->posts} p JOIN {$GLOBALS['wpdb']->postmeta} m ON m.post_id = p.ID WHERE m.meta_key = '_sku' AND m.meta_value = %s", $sku ) );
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
