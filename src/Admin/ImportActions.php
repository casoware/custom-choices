<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

use Casoware\CustomChoices\Catalog\FoundProduct;
use Casoware\CustomChoices\Catalog\ShopNumber;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\NotAllowed;
use Casoware\CustomChoices\Import\PlanCsv;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\SourceOption;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Storage\Refused;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Carries out what the forms of the import screen ask for, and goes back to the screen with a message. The import
 * itself checks again who may do it.
 */
final readonly class ImportActions {
	private const MAX_FILE = 16777216;

	private const MAX_TEXT = 200;

	/** Entries that were refused, for the next page. */
	private const REFUSED = 'cwchoice_import_refused_';

	private ImportMany $many;

	public function __construct( private Importer $importer ) {
		$this->many = new ImportMany( $importer );
	}

	public function register(): void {
		add_action( 'admin_post_' . ImportForm::ACTION, array( $this, 'handle' ) );
	}

	public function handle(): void {
		$operation = self::text( 'do' );
		$host_id   = absint( self::text( 'host' ) );

		check_admin_referer( ImportForm::nonce( $operation, $host_id ) );

		if ( ! current_user_can( LibraryPage::CAPABILITY ) ) {
			self::forbid();
		}

		// Decisions that did not arrive would look as if somebody had taken them back.
		if ( '1' !== self::text( ImportForm::END ) ) {
			ImportForm::say( 'error', array( __( 'The form did not arrive as a whole, so nothing was saved. The setting max_input_vars or the size limit of PHP may be too small.', 'casoware-custom-choices' ) ) );
			self::go( ImportPage::url( $host_id ) );
		}

		$to = ImportPage::url( $host_id );

		try {
			$said = $this->run( $operation, $host_id );
			$to   = $said[2] ?? $to;
			ImportForm::say( $said[0], $said[1] );
		} catch ( NotAllowed ) {
			self::forbid();
		} catch ( Unreadable $error ) {
			ImportForm::say( 'error', array( __( 'The file cannot be read, and nothing was changed.', 'casoware-custom-choices' ), ImportText::unreadable( $error ) ) );
		} catch ( ImportRefused $refused ) {
			ImportForm::say( 'error', self::refusal( $refused, $host_id ) );
		} catch ( Refused ) {
			ImportForm::say( 'error', array( __( 'Somebody else is working on this product, or has just changed its new options. Look at it again.', 'casoware-custom-choices' ) ) );
		} catch ( Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			ImportForm::say( 'error', array( __( 'That did not work. What shoppers see is as the status says; the log of WooCommerce has the reason.', 'casoware-custom-choices' ) ) );
		}

		self::go( $to );
	}

	/** Names an option as it was shown, so that a decision never lands on another one. */
	public static function seen( SourceOption $option ): string {
		return substr( hash( 'sha256', "$option->index\0$option->label\0$option->price\0$option->price_type" ), 0, 16 );
	}

	/**
	 * What was typed for the options that were refused, once.
	 *
	 * @return array<string, array{message: string, use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>}> By ID of
	 *         the dropdown and index of the option, such as `27:1`.
	 */
	public static function refused( int $host_id ): array {
		$name = self::REFUSED . get_current_user_id();
		$kept = get_transient( $name );
		delete_transient( $name );

		return is_array( $kept ) && $host_id === $kept[0] ? $kept[1] : array();
	}

	/**
	 * @return array{0: string, 1: list<string>, 2?: string} What to say, and where when it is not the screen of the product.
	 */
	private function run( string $operation, int $host_id ): array {
		return match ( $operation ) {
			'source'    => $this->read_source(),
			'scope'     => $this->declare_scope(),
			'many'      => $this->treat_many(),
			'switch_many' => $this->switch_many(),
			'download'  => $this->download(),
			'decide'    => $this->decide( $host_id ),
			'approve'   => $this->approve( $host_id ),
			'apply'     => $this->apply( $host_id ),
			'activate'  => $this->activate( $host_id ),
			'roll_back' => $this->roll_back( $host_id ),
			'settle'    => $this->settle( $host_id ),
			default     => self::forbid(),
		};
	}

	/** @return array{string, list<string>} */
	private function read_source(): array {
		if ( 'store' === self::text( 'from' ) ) {
			$this->importer->use_store();

			return array( 'success', array( __( 'The products of this store are read.', 'casoware-custom-choices' ) ) );
		}

		$file  = $_FILES['file'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- handle() has checked the nonce, and every part is checked below.
		$path  = is_array( $file ) && is_string( $file['tmp_name'] ?? null ) ? $file['tmp_name'] : '';
		$error = is_array( $file ) ? (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) : UPLOAD_ERR_NO_FILE;

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return array( 'error', array( __( 'Choose a file first.', 'casoware-custom-choices' ) ) );
		}

		if ( in_array( $error, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) || (int) ( $file['size'] ?? 0 ) > self::MAX_FILE ) {
			Unreadable::because( 'file_too_long' );
		}

		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $path ) ) {
			return array( 'error', array( __( 'The file did not arrive. Try it again.', 'casoware-custom-choices' ) ) );
		}

		// PHP deletes the file at the end of the request. It never gets an address of its own.
		$this->importer->use_file( sanitize_file_name( (string) $file['name'] ), (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.

		/* translators: %d: number of products. */
		return array( 'success', array( sprintf( _n( 'The file is read. It has %d product with dropdowns.', 'The file is read. It has %d products with dropdowns.', count( $this->importer->working()->products ), 'casoware-custom-choices' ), count( $this->importer->working()->products ) ) ) );
	}

	/** @return array{string, list<string>} */
	private function declare_scope(): array {
		$this->importer->declare_scope( self::text( 'scope' ) );

		return array( 'success', array( __( 'The answer is saved. Products that were approved with another answer have to be approved again.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{0: string, 1: list<string>, 2?: string} */
	private function treat_many(): array {
		$operation = self::text( 'many' );
		$chosen    = self::ids( 'chosen' );
		$to        = ImportPage::url( page: max( 1, absint( self::text( 'paged' ) ) ) );

		if ( array() === $chosen ) {
			return array( 'warning', array( __( 'Tick at least one product in the list first.', 'casoware-custom-choices' ) ), $to );
		}

		if ( in_array( $operation, ImportMany::SWITCHING, true ) ) {
			ImportMany::keep( $chosen );
			self::go( add_query_arg( 'ask', $operation, $to ) );
		}

		if ( ! in_array( $operation, array( ImportMany::APPROVE, ImportMany::PREPARE, ImportMany::BOTH ), true ) ) {
			self::forbid();
		}

		return array( ...$this->many->run( $operation, $chosen, $chosen, array_filter( self::map( 'seen' ), is_string( ... ) ) ), $to . '#cwchoice-products' );
	}

	/** @return array{0: string, 1: list<string>, 2?: string} */
	private function switch_many(): array {
		$operation = self::text( 'way' );
		$carts     = array_map( absint( ... ), self::map( 'going' ) );
		$chosen    = self::ids( 'chosen' );
		$to        = ImportPage::url( page: max( 1, absint( self::text( 'paged' ) ) ) );

		if ( ! in_array( $operation, ImportMany::SWITCHING, true ) ) {
			self::forbid();
		}

		if ( array_sum( $carts ) > 0 && '1' !== self::text( 'carts' ) ) {
			$carts = array_fill_keys( array_keys( $carts ), 0 );
		}

		return array( ...$this->many->run( $operation, array_map( absint( ... ), array_keys( $carts ) ), $chosen, carts: $carts ), $to . '#cwchoice-products' );
	}

	private function download(): never {
		wc_set_time_limit( 0 );
		$plan   = $this->importer->plan();
		$is_csv = 'csv' === self::text( 'as' );
		$text   = $is_csv ? PlanCsv::of( $plan, ImportText::problem( ... ) ) : $plan->to_json();

		nocache_headers();
		header( 'Content-Type: ' . ( $is_csv ? 'text/csv' : 'application/json' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="import-plan.' . ( $is_csv ? 'csv' : 'json' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $text ) );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A file, not a page.
		exit;
	}

	/** @return array{0: string, 1: list<string>, 2?: string} */
	private function decide( int $host_id ): array {
		NotAllowed::check( $host_id );
		$host = $this->importer->plan( array( $host_id ) )->host( $host_id );

		if ( null === $host ) {
			return array( 'error', array( __( 'The product is not in the source any more.', 'casoware-custom-choices' ) ) );
		}

		$seen = self::map( 'seen' );

		// Before anything else, so that no part is created for a form that is out of date.
		foreach ( $host->source->groups as $group ) {
			foreach ( $group->options as $option ) {
				if ( $option->is_visible && self::seen( $option ) !== ( $seen[ $group->field_id ][ $option->index ] ?? null ) ) {
					return array( 'error', array( __( 'The options have changed while you were reading. Nothing was saved.', 'casoware-custom-choices' ) ) );
				}
			}
		}

		$creates  = self::text( 'create' );
		$draft    = null;
		$mapping  = array();
		$everyone = array();
		$refused  = array();
		$problems = array();

		foreach ( $host->source->groups as $group ) {
			foreach ( $group->options as $option ) {
				$decision = $host->decision( $group, $option );
				$at       = "$group->field_id:$option->index";

				if ( $option->is_visible ) {
					$typed = self::typed( $group->field_id, $option->index );
					$found = $this->decision( $option, $typed, $at === $creates );

					if ( is_string( $found ) ) {
						// What was decided before stays.
						$problems[]     = "$option->label: $found";
						$refused[ $at ] = array( 'message' => $found ) + $typed;
					} else {
						$decision = $found;
						$draft    = $at === $creates ? $found?->part_id() : $draft;

						if ( null !== $decision && '1' === $typed['alike'] ) {
							$everyone[] = array( $option, $decision );
						}
					}
				}

				if ( null !== $decision ) {
					$mapping[ $group->field_id ][ $option->index ] = $decision;
				}
			}
		}

		if ( array() !== $refused ) {
			set_transient( self::REFUSED . get_current_user_id(), array( $host_id, $refused ), HOUR_IN_SECONDS );
		}

		$this->importer->decide( $host_id, $mapping );
		$others = array_unique( array_merge( ...array_map( fn( array $pair ): array => $this->importer->decide_alike( ...$pair ), $everyone ) ) );
		$said   = array( array() === $problems ? __( 'The decisions are saved.', 'casoware-custom-choices' ) : __( 'The other decisions are saved.', 'casoware-custom-choices' ) );

		if ( array() !== $everyone ) {
			$count = count( array_diff( $others, array( $host_id ) ) );
			/* translators: %d: number of products. */
			$said[] = sprintf( _n( 'The same was decided on %d other product. Look at it before you approve it.', 'The same was decided on %d other products. Look at each before you approve it.', $count, 'casoware-custom-choices' ), $count );
		}

		if ( null === $draft ) {
			return array( array() === $problems ? 'success' : 'error', array( ...$problems, ...$said ) );
		}

		$said[] = __( 'The new product is a draft. Finish and publish it, then reload this page. If no new tab has opened, use the link at the option.', 'casoware-custom-choices' );

		// The script of the page opens the draft in a tab of its own.
		return array( array() === $problems ? 'success' : 'error', array( ...$problems, ...$said ), add_query_arg( 'created', $draft, ImportPage::url( $host_id ) ) . '#cwchoice-' . str_replace( ':', '-', $creates ) );
	}

	/**
	 * What the form says about one option.
	 *
	 * @return array{use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>} The price is null when the form had no field for it, and the variations when it did not show those of the product.
	 */
	private static function typed( string $field_id, int $index ): array {
		$text   = static function ( string $name ) use ( $field_id, $index ): ?string {
			$options = self::map( $name )[ $field_id ] ?? null;
			$value   = is_array( $options ) ? $options[ $index ] ?? null : null;

			return is_string( $value ) ? trim( mb_substr( $value, 0, self::MAX_TEXT ) ) : null;
		};
		$ticked = self::map( 'variations' )[ $field_id ][ $index ] ?? array();
		$new    = self::map( 'new' )[ $field_id ] ?? null;
		$new    = is_array( $new ) ? $new[ $index ] ?? null : null;

		return array(
			'use'        => $text( 'use' ) ?? '',
			'part'       => $text( 'part' ) ?? '',
			'supplied'   => $text( 'supplied' ) ?? '',
			'price'      => $text( 'price' ),
			'alike'      => $text( 'alike' ) ?? '',
			'variations' => "#{$text( 'family' )}" === $text( 'part' ) ? array_map( absint( ... ), array_values( (array) $ticked ) ) : null,
			'new'        => is_array( $new ) ? array_filter( $new, is_string( ... ) ) : array(),
		);
	}

	/**
	 * Create a draft for an option for which there is no product yet.
	 *
	 * @param array{supplied: string, new: array<string, string>, ...} $typed See typed().
	 */
	private static function create_part( array $typed ): WP_REST_Response {
		$new     = $typed['new'];
		$request = new WP_REST_Request( 'POST', '/casoware-custom-choices/v1/products' );
		$request->set_body_params(
			array(
				'kind'  => 'virtual' === $typed['supplied'] ? 'service' : 'part',
				'name'  => $new['name'] ?? '',
				'sku'   => $new['sku'] ?? '',
				'price' => $new['price'] ?? '',
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * What somebody has decided about an option.
	 *
	 * @param array{use: string, part: string, supplied: string, price: string|null, alike: string, variations: list<int>|null, new: array<string, string>} $typed See typed().
	 * @param bool $is_new Whether its product has to be created first.
	 * @return Decision|string|null Null when it is still open. A text says why it cannot be used.
	 */
	private function decision( SourceOption $option, array $typed, bool $is_new ): Decision|string|null {
		if ( Decision::PART !== $typed['use'] ) {
			return match ( $typed['use'] ) {
				Decision::ANSWER => Decision::answer( $option->label ),
				Decision::BASE   => Decision::base( $option->label ),
				default          => null,
			};
		}

		$decimals = wc_get_price_decimals();
		$old      = ShopNumber::amount( $option->price, $decimals ) ?? 0;
		$amount   = null === $typed['price'] ? $old : self::amount( $typed['price'], $decimals );

		// Before the product is created, which cannot be tried a second time with the same SKU.
		if ( null === $amount ) {
			return ImportText::bad_price();
		}

		// An unchanged price stays the one of the old option, whatever that is later.
		$price = $amount === $old ? null : Money::format( $amount, $decimals );
		$part  = $typed['part'];

		if ( $is_new ) {
			$created = self::create_part( $typed );

			if ( 201 !== $created->get_status() ) {
				return (string) ( $created->get_data()['message'] ?? '' );
			}

			$part = "#{$created->get_data()['id']}";
		}

		if ( '' === $part ) {
			return null === $price ? null : __( 'Enter the product as well. The price is saved together with it.', 'casoware-custom-choices' );
		}

		try {
			$found = $this->importer->part( $part )->product;
		} catch ( ImportRefused $refused ) {
			return ImportText::problem( $refused->problems[0] );
		}

		if ( ProductType::Variable === $found->type ) {
			return $this->one_of( $option, $typed, $found, $price );
		}

		return Decision::part( $option->label, $found->parent_id ?? $found->id, null === $found->parent_id ? null : $found->id, $typed['supplied'], $price );
	}

	/**
	 * A product with variations: those that are ticked, or all that can be sold as a part when it was entered just now.
	 *
	 * @param array{supplied: string, variations: list<int>|null, ...} $typed See typed().
	 */
	private function one_of( SourceOption $option, array $typed, Product $product, ?string $price ): Decision|string {
		$family = $this->importer->with_variations( $product->id );
		$known  = array_map( static fn( FoundProduct $variation ): int => $variation->product->id, $family->variations );
		$chosen = array_values( array_intersect( $known, $typed['variations'] ?? $family->fitting() ) );

		if ( array() === $chosen ) {
			$cause = $family->variations[0]->problems[0] ?? null;

			return null !== $typed['variations'] || null === $cause
				? __( 'Tick at least one variation, or choose another product.', 'casoware-custom-choices' )
				: __( 'None of its variations can be a part of another product yet.', 'casoware-custom-choices' ) . ' ' . ImportText::problem( new Problem( $cause, '', 'part_not_ready', number: $known[0] ) );
		}

		return Decision::one_of( $option->label, $product->id, $chosen, $typed['supplied'], $price );
	}

	/**
	 * An amount as the shop writes it, in minor units. Like the price fields of WooCommerce it takes no separator for
	 * thousands, because "4.500" means different things in different shops.
	 *
	 * @return int|null Null when it is not an amount, is below zero or has more decimals than the currency.
	 */
	private static function amount( string $text, int $decimals ): ?int {
		$point = preg_quote( wc_get_price_decimal_separator(), '/' );

		return 1 === preg_match( "/^([0-9]*)(?:$point([0-9]{0,$decimals}))?$/D", $text, $digits ) ? ShopNumber::amount( $digits[1] . '.' . ( $digits[2] ?? '' ), $decimals ) : null;
	}

	/** @return array{string, list<string>} */
	private function approve( int $host_id ): array {
		$this->importer->approve( array( $host_id => self::text( 'seen' ) ), '1' === self::text( 'incomplete' ) );

		return array( 'success', array( __( 'The product is approved. Shoppers see no change.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{string, list<string>} */
	private function apply( int $host_id ): array {
		$stored = $this->importer->apply( array( $host_id ) );

		return array( 'success', array( array() === $stored ? __( 'The new options were prepared before. Nothing has changed.', 'casoware-custom-choices' ) : __( 'The new options are prepared. The old dropdowns stay for now.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{string, list<string>} */
	private function activate( int $host_id ): array {
		$knows_carts = '1' === self::text( 'carts' );
		$is_new      = $this->importer->activate( $host_id, $knows_carts );

		return array( 'success', array( $is_new ? ( ImportText::is_unpublished( $host_id ) ? __( 'The product is live. Shoppers see it once you publish it.', 'casoware-custom-choices' ) : __( 'The product is live. Shoppers see the new options.', 'casoware-custom-choices' ) ) : __( 'The product was live already.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{string, list<string>} */
	private function roll_back( int $host_id ): array {
		$knows_carts = '1' === self::text( 'carts' );
		$is_new      = $this->importer->roll_back( $host_id, $knows_carts );

		return array( 'success', array( $is_new ? __( 'The product has its old dropdowns back, exactly as they were.', 'casoware-custom-choices' ) : __( 'The product has its old dropdowns already.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{string, list<string>} */
	private function settle( int $host_id ): array {
		NotAllowed::check( $host_id );
		$this->importer->settle( $host_id );

		return array( 'success', array( __( 'Done. The status says what shoppers see now.', 'casoware-custom-choices' ) ) );
	}

	/**
	 * Where the screen speaks of a fault in the plugin, the log says which.
	 *
	 * @param list<Problem> $problems
	 */
	public static function log_faults( array $problems, int $host_id ): void {
		foreach ( $problems as $problem ) {
			if ( in_array( $problem->reason, array( Problem::FAULT, 'other_definition' ), true ) ) {
				wc_get_logger()->error( "Import of product $host_id: {$problem->error->value} at \"$problem->property\" of the definition.", array( 'source' => 'casoware-custom-choices' ) );
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private static function refusal( ImportRefused $refused, int $host_id ): array {
		$lines = array( __( 'Nothing was changed.', 'casoware-custom-choices' ) );
		self::log_faults( $refused->problems, $host_id );

		foreach ( ImportText::lines( $refused->problems ) as list( $text, $problem ) ) {
			$id      = (int) $problem->path;
			$lines[] = ( $id > 0 && $id !== $host_id ? get_the_title( $id ) . ': ' : '' ) . $text;
		}

		return $lines;
	}

	private static function text( string $name ): string {
		$value = $_POST[ $name ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- handle() checks the nonce first, and texts are only compared or looked up.

		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	/**
	 * A field of the form with one value for each option.
	 *
	 * @return array<array-key, mixed>
	 */
	private static function map( string $name ): array {
		$value = $_POST[ $name ] ?? array(); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- See text().

		return is_array( $value ) ? map_deep( wp_unslash( $value ), 'sanitize_text_field' ) : array();
	}

	/**
	 * Products that a form names.
	 *
	 * @return list<int>
	 */
	private static function ids( string $name ): array {
		return array_values( array_unique( array_filter( array_map( absint( ... ), array_filter( self::map( $name ), is_string( ... ) ) ) ) ) );
	}

	private static function go( string $to ): never {
		wp_safe_redirect( $to );
		exit;
	}

	private static function forbid(): never {
		wp_die( esc_html__( 'You are not allowed to do that.', 'casoware-custom-choices' ), '', array( 'response' => 403 ) );
	}
}
