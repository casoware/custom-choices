<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Admin;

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

	public function __construct( private Importer $importer ) {}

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
			self::back( $host_id );
		}

		try {
			$said = $this->run( $operation, $host_id );
			ImportForm::say( ...$said );
		} catch ( NotAllowed ) {
			self::forbid();
		} catch ( Unreadable $error ) {
			ImportForm::say( 'error', array( __( 'The file cannot be read, and nothing was changed.', 'casoware-custom-choices' ), ImportText::unreadable( $error ) ) );
		} catch ( ImportRefused $refused ) {
			ImportForm::say( 'error', self::refusal( $refused, $host_id ) );
		} catch ( Refused ) {
			ImportForm::say( 'error', array( __( 'Somebody else is working on this product, or has just changed its definition. Look at it again.', 'casoware-custom-choices' ) ) );
		} catch ( Throwable $error ) {
			wc_get_logger()->error( $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
			ImportForm::say( 'error', array( __( 'That did not work. What the shop sells is as the status says; the log of WooCommerce has the reason.', 'casoware-custom-choices' ) ) );
		}

		self::back( $host_id );
	}

	/** Names an option as it was shown, so that a decision never lands on another one. */
	public static function seen( SourceOption $option ): string {
		return substr( hash( 'sha256', "$option->index\0$option->label\0$option->price\0$option->price_type" ), 0, 16 );
	}

	/**
	 * @return array{string, list<string>} What to say.
	 */
	private function run( string $operation, int $host_id ): array {
		return match ( $operation ) {
			'source'    => $this->read_source(),
			'scope'     => $this->declare_scope(),
			'many'      => $this->treat_many(),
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

	/** @return array{string, list<string>} */
	private function treat_many(): array {
		$seen = array_filter( array_combine( array_map( absint( ... ), array_keys( self::map( 'seen' ) ) ), self::map( 'seen' ) ), is_string( ... ) );

		if ( array() === $seen ) {
			return array( 'warning', array( __( 'Choose at least one product. Only products without anything to do can be chosen.', 'casoware-custom-choices' ) ) );
		}

		if ( 'approve' === self::text( 'many' ) ) {
			$this->importer->approve( $seen );

			/* translators: %d: number of products. */
			return array( 'success', array( sprintf( _n( '%d product is approved.', '%d products are approved.', count( $seen ), 'casoware-custom-choices' ), count( $seen ) ) ) );
		}

		$stored = count( $this->importer->apply( array_keys( $seen ) ) );

		$text = 0 === $stored
			? __( 'The drafts were stored before. Nothing has changed.', 'casoware-custom-choices' )
			: sprintf(
				/* translators: %d: number of drafts. */
				_n( '%d draft is stored. The shop has not changed.', '%d drafts are stored. The shop has not changed.', $stored, 'casoware-custom-choices' ),
				$stored
			);

		return array( 'success', array( $text ) );
	}

	private function download(): never {
		wc_set_time_limit( 0 );
		$plan   = $this->importer->plan();
		$is_csv = 'csv' === self::text( 'as' );
		$text   = $is_csv ? PlanCsv::of( $plan ) : $plan->to_json();

		nocache_headers();
		header( 'Content-Type: ' . ( $is_csv ? 'text/csv' : 'application/json' ) . '; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="import-plan.' . ( $is_csv ? 'csv' : 'json' ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $text ) );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A file, not a page.
		exit;
	}

	/** @return array{string, list<string>} */
	private function decide( int $host_id ): array {
		NotAllowed::check( $host_id );
		$host = $this->importer->plan( array( $host_id ) )->host( $host_id );

		if ( null === $host ) {
			return array( 'error', array( __( 'The product is not in the source any more.', 'casoware-custom-choices' ) ) );
		}

		list( $uses, $parts, $supplied, $seen, $alike ) = array_map( self::map( ... ), array( 'use', 'part', 'supplied', 'seen', 'alike' ) );

		// Before anything else, so that no part is created for a form that is out of date.
		foreach ( $host->source->groups as $group ) {
			foreach ( $group->options as $option ) {
				if ( $option->is_visible && self::seen( $option ) !== ( $seen[ $group->field_id ][ $option->index ] ?? null ) ) {
					return array( 'error', array( __( 'The options have changed while you were reading. Nothing was saved.', 'casoware-custom-choices' ) ) );
				}
			}
		}

		$creates  = self::text( 'create' );
		$created  = '' === $creates ? new WP_REST_Response() : self::create_part( $creates );
		$mapping  = array();
		$everyone = array();
		$problems = array();

		foreach ( $host->source->groups as $group ) {
			foreach ( $group->options as $option ) {
				$at = fn( array $values ): string => is_array( $values[ $group->field_id ] ?? null ) && is_string( $values[ $group->field_id ][ $option->index ] ?? null ) ? trim( mb_substr( $values[ $group->field_id ][ $option->index ], 0, self::MAX_TEXT ) ) : '';

				if ( ! $option->is_visible ) {
					$decision = $host->decision( $group, $option );
				} elseif ( "$group->field_id:$option->index" === $creates && 201 !== $created->get_status() ) {
					$decision   = null;
					$problems[] = "$option->label: " . ( $created->get_data()['message'] ?? '' );
				} else {
					try {
						$part     = "$group->field_id:$option->index" === $creates ? "#{$created->get_data()['id']}" : $at( $parts );
						$decision = $this->decision( $option, $at( $uses ), $part, $at( $supplied ) );
					} catch ( ImportRefused $refused ) {
						$decision   = null;
						$problems[] = "$option->label: " . ImportText::problem( $refused->problems[0] );
					}
				}

				if ( null !== $decision ) {
					$mapping[ $group->field_id ][ $option->index ] = $decision;

					if ( '1' === $at( $alike ) ) {
						$everyone[] = array( $option, $decision );
					}
				}
			}
		}

		$this->importer->decide( $host_id, $mapping );
		$others = array_unique( array_merge( ...array_map( fn( array $pair ): array => $this->importer->decide_alike( ...$pair ), $everyone ) ) );
		$said   = array( array() === $problems ? __( 'The decisions are saved.', 'casoware-custom-choices' ) : __( 'The other decisions are saved.', 'casoware-custom-choices' ) );

		if ( array() !== $everyone ) {
			$count = count( array_diff( $others, array( $host_id ) ) );
			/* translators: %d: number of products. */
			$said[] = sprintf( _n( 'The same was decided on %d other product. Look at it before you approve it.', 'The same was decided on %d other products. Look at each before you approve it.', $count, 'casoware-custom-choices' ), $count );
		}

		return array( array() === $problems ? 'success' : 'error', array( ...$problems, ...$said ) );
	}

	/**
	 * Create a draft for an option for which there is no product yet.
	 *
	 * @param string $option ID of its dropdown and its index, such as `27:1`.
	 */
	private static function create_part( string $option ): WP_REST_Response {
		list( $field_id, $index ) = explode( ':', "$option:" );

		$new     = self::map( 'new' )[ $field_id ][ $index ] ?? null;
		$new     = is_array( $new ) ? array_filter( $new, is_string( ... ) ) : array();
		$request = new WP_REST_Request( 'POST', '/casoware-custom-choices/v1/products' );
		$request->set_body_params(
			array(
				'kind'  => 'virtual' === ( self::map( 'supplied' )[ $field_id ][ $index ] ?? '' ) ? 'service' : 'part',
				'name'  => $new['name'] ?? '',
				'sku'   => $new['sku'] ?? '',
				'price' => $new['price'] ?? '',
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * @throws ImportRefused When there is no such product.
	 */
	private function decision( SourceOption $option, string $purpose, string $part, string $supplied ): ?Decision {
		if ( Decision::PART === $purpose && '' !== $part ) {
			$found = $this->importer->part( $part )->product;

			return Decision::part( $option->label, $found->parent_id ?? $found->id, null === $found->parent_id ? null : $found->id, $supplied );
		}

		return match ( $purpose ) {
			Decision::ANSWER => Decision::answer( $option->label ),
			Decision::BASE   => Decision::base( $option->label ),
			default          => null,
		};
	}

	/** @return array{string, list<string>} */
	private function approve( int $host_id ): array {
		$this->importer->approve( array( $host_id => self::text( 'seen' ) ), '1' === self::text( 'incomplete' ) );

		return array( 'success', array( __( 'The import of this product is approved. The shop has not changed.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{string, list<string>} */
	private function apply( int $host_id ): array {
		$stored = $this->importer->apply( array( $host_id ) );

		return array( 'success', array( array() === $stored ? __( 'The draft was stored before. Nothing has changed.', 'casoware-custom-choices' ) : __( 'The draft is stored. The shop has not changed.', 'casoware-custom-choices' ) ) );
	}

	/** @return array{string, list<string>} */
	private function activate( int $host_id ): array {
		$knows_carts = '1' === self::text( 'carts' );
		$is_new      = $this->importer->activate( $host_id, $knows_carts );

		return array( 'success', array( $is_new ? __( 'The definition sells the options now, and the old dropdowns are put aside.', 'casoware-custom-choices' ) : __( 'The product uses its definition already.', 'casoware-custom-choices' ) ) );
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

		return array( 'success', array( __( 'Done. The status says what the shop sells now.', 'casoware-custom-choices' ) ) );
	}

	/**
	 * @return list<string>
	 */
	private static function refusal( ImportRefused $refused, int $host_id ): array {
		$lines = array( __( 'Nothing was changed.', 'casoware-custom-choices' ) );

		foreach ( $refused->problems as $problem ) {
			$id      = (int) $problem->path;
			$lines[] = ( $id > 0 && $id !== $host_id ? get_the_title( $id ) . ': ' : '' ) . ImportText::problem( $problem );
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

	private static function back( int $host_id ): never {
		wp_safe_redirect( ImportPage::url( $host_id ) );
		exit;
	}

	private static function forbid(): never {
		wp_die( esc_html__( 'You are not allowed to do that.', 'casoware-custom-choices' ), '', array( 'response' => 403 ) );
	}
}
