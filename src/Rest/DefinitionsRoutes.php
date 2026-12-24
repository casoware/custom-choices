<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use Casoware\CustomChoices\Catalog\LibraryFilters;
use Casoware\CustomChoices\Catalog\LibrarySearch;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Quote\ImpactReport;
use Casoware\CustomChoices\Quote\QuoteService;
use Casoware\CustomChoices\Quote\Rejection;
use Casoware\CustomChoices\Storage\DefinitionCopy;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionState;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\InUse;
use Casoware\CustomChoices\Storage\LibraryQuery;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Closure;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `definitions`: everything that the library and the editor need. Only for staff who may manage definitions.
 *
 * Documents travel as JSON text, because WordPress turns an empty object into an empty list.
 */
final readonly class DefinitionsRoutes {
	private const CAPABILITY = 'cwchoice_manage';

	private const BASE = '/definitions';

	private const KEY = '/(?P<key>[A-Za-z][A-Za-z0-9_-]{0,63})';

	private const MAX_DOCUMENT = 1048576;

	private const MAX_PER_PAGE = 100;

	/** Of a role, an attribute and other short texts. */
	private const MAX_NAME = 200;

	public function __construct(
		private Definitions $definitions,
		private Revisions $revisions,
		private LibrarySearch $library,
		private Publisher $publisher,
		private ImpactReport $impact,
		private QuoteService $quotes,
	) {}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'add' ) );
		add_filter( 'rest_request_after_callbacks', array( $this, 'finish' ), 10, 3 );
	}

	public function add(): void {
		$id       = self::integer( 'ID in the store.' );
		$lock     = self::integer( 'Lock version of the definition that the author has seen.', true );
		$title    = self::text( 'Title for staff.', true );
		$document = self::text( 'Definition as JSON text.', true );
		$cursor   = self::integer( '`next` of the part before.', false, 0 );
		$expected = array(
			'description' => 'Published revision that the author has seen, null for none.',
			'type'        => array( 'integer', 'null' ),
		);

		$this->route(
			'',
			'GET',
			$this->list( ... ),
			array(
				'status'    => self::choice( 'Only definitions of this status. Without it all but those in the trash.', array_column( DefinitionStatus::cases(), 'value' ) ),
				'search'    => self::text( 'Part of the title or the ID.' ),
				'product'   => $id,
				'variation' => $id,
				'category'  => $id,
				'tag'       => $id,
				'sku'       => self::text( 'SKU of a product that gets choices or is one.' ),
				'field'     => self::text( 'Part of the label or the ID of a field.' ),
				'component' => $id,
				'page'      => self::integer( 'Page, from 1.' ) + array( 'default' => 1 ),
				'perPage'   => self::integer( 'Definitions on a page.' ) + array(
					'default' => 20,
					'maximum' => self::MAX_PER_PAGE,
				),
				'orderby'   => self::choice( 'Order.', LibraryQuery::ORDERS ) + array( 'default' => 'updated' ),
				'order'     => self::choice( 'Direction. The latest change comes first by default, otherwise the smallest value.', array( 'asc', 'desc' ) ),
			)
		);
		$this->route( '', 'POST', $this->create( ... ), compact( 'title', 'document' ) );
		$this->route( self::KEY, 'GET', $this->one( ... ) );
		$this->route( self::KEY, 'PUT', $this->save( ... ), compact( 'title', 'document' ) + array( 'lockVersion' => $lock ) );
		$this->route( self::KEY . '/clone', 'POST', $this->copy( ... ), compact( 'title' ) );
		$this->route(
			self::KEY . '/status',
			'POST',
			$this->change_status( ... ),
			array(
				'to'          => self::choice( 'New status.', array( 'paused', 'published', 'trashed', 'restored' ), true ),
				'lockVersion' => $lock,
			)
		);
		$this->route( self::KEY . '/validate', 'POST', $this->validate( ... ), compact( 'document', 'cursor' ) );
		$this->route(
			self::KEY . '/impact',
			'POST',
			$this->preview_change( ... ),
			array(
				'change'   => self::choice( 'What is about to be done.', array( 'publish', 'pause', 'trash', 'rollback', 'resume' ), true ),
				'revision' => self::integer( 'Revision to go back to.' ),
				'cursor'   => $cursor,
				'basis'    => self::text( '`basis` of the first part.' ),
			)
		);
		$this->route(
			self::KEY . '/publish',
			'POST',
			$this->publish( ... ),
			array(
				'lockVersion'      => $lock,
				'expectedRevision' => $expected,
			)
		);
		$this->route(
			self::KEY . '/rollback',
			'POST',
			$this->roll_back( ... ),
			array(
				'lockVersion'      => $lock,
				'expectedRevision' => $expected,
				'toRevision'       => self::integer( 'Revision whose content is published again.', true ),
			)
		);
		$this->route( self::KEY . '/revisions', 'GET', $this->history( ... ) );
		$this->route( self::KEY . '/revisions/(?P<revision>[1-9][0-9]{0,8})', 'GET', $this->revision( ... ) );
		$this->route(
			self::KEY . '/preview',
			'POST',
			$this->preview( ... ),
			array(
				'document'    => $document,
				'hostId'      => self::integer( 'Product to look at.', true ),
				'variationId' => $id,
				'attributes'  => array(
					'description'          => 'Attributes of the product, by name.',
					'type'                 => 'object',
					'default'              => array(),
					'maxProperties'        => 50,
					'additionalProperties' => array(
						'type'      => 'string',
						'maxLength' => self::MAX_NAME,
					),
				),
				'quantity'    => self::integer( 'Number of products.' ) + array( 'default' => 1 ),
				'selection'   => self::text( 'JSON text with `answers`, `choices` and `bindingAttributes`. Without it, what the definition preselects.' ),
				'role'        => self::text( 'Role whose prices count; empty for a guest.' ) + array( 'default' => '' ),
			)
		);
	}

	/**
	 * Gives whatever WordPress says about these routes the form that their other answers have, and lets nobody without
	 * the capability learn more than that: WordPress looks at the arguments first.
	 *
	 * @param mixed $response WP_REST_Response or WP_Error.
	 */
	public function finish( mixed $response, mixed $handler, WP_REST_Request $request ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		if ( ! str_starts_with( $request->get_route() . '/', '/' . QuoteRoute::NAMESPACE . self::BASE . '/' ) || ! $response instanceof WP_Error ) {
			return $response;
		}

		$denied = $this->allow();

		return DefinitionsAnswer::of_wordpress( true === $denied ? $response : $denied );
	}

	/** Of every route here. */
	public function allow(): true|WP_Error {
		if ( current_user_can( self::CAPABILITY ) ) {
			return true;
		}

		return new WP_Error(
			'cwchoice_forbidden',
			is_user_logged_in() ? __( 'You are not allowed to manage custom choices.', 'casoware-custom-choices' ) : __( 'Please log in again.', 'casoware-custom-choices' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	private function list( WP_REST_Request $request ): WP_REST_Response {
		$order_by = (string) $request['orderby'];
		$order    = $request['order'] ?? ( 'updated' === $order_by ? 'desc' : 'asc' );
		$per_page = (int) $request['perPage'];
		$query    = new LibraryQuery(
			null === $request['status'] ? null : DefinitionStatus::from( $request['status'] ),
			trim( (string) $request['search'] ),
			$order_by,
			'desc' === $order,
			(int) $request['page'],
			$per_page
		);

		$page = $this->library->page(
			$query,
			new LibraryFilters( $request['product'], $request['variation'], $request['category'], $request['tag'], self::filled( $request['sku'] ), self::filled( $request['field'] ), $request['component'] )
		);

		return QuoteRoute::respond(
			array(
				'items'  => DefinitionsView::items( $page ),
				'total'  => $page->total,
				'pages'  => (int) ceil( $page->total / $per_page ),
				'counts' => $page->counts,
			)
		);
	}

	private function create( WP_REST_Request $request ): WP_REST_Response {
		return $this->show( $this->definitions->create( self::title( $request ), self::document( $request ) ), 201 );
	}

	private function one( WP_REST_Request $request ): WP_REST_Response {
		return $this->show( $this->stored( $request ) );
	}

	private function save( WP_REST_Request $request ): WP_REST_Response {
		return $this->show( $this->definitions->save_draft( $this->stored( $request )->key, (int) $request['lockVersion'], self::title( $request ), self::document( $request ) ) );
	}

	private function copy( WP_REST_Request $request ): WP_REST_Response {
		return $this->show( $this->definitions->create( self::title( $request ), DefinitionCopy::of( $this->stored( $request )->draft ) ), 201 );
	}

	private function change_status( WP_REST_Request $request ): WP_REST_Response {
		$key  = $this->stored( $request )->key;
		$lock = (int) $request['lockVersion'];

		return $this->show(
			match ( $request['to'] ) {
				'paused'    => $this->definitions->pause( $key, $lock ),
				'published' => $this->publisher->resume( $key, $lock ),
				'trashed'   => $this->definitions->trash( $key, $lock ),
				default     => $this->definitions->restore( $key, $lock ),
			}
		);
	}

	private function validate( WP_REST_Request $request ): WP_REST_Response {
		$found = $this->publisher->findings( $this->stored( $request ), self::document( $request ), (int) $request['cursor'] );

		return QuoteRoute::respond(
			array(
				'valid'    => array() === $found->issues && array() === $found->problems,
				'issues'   => DefinitionsAnswer::issues( $found->issues ),
				'problems' => DefinitionsAnswer::problems( $found->problems ),
				'next'     => $found->next,
			)
		);
	}

	private function preview_change( WP_REST_Request $request ): WP_REST_Response {
		$stored = $this->stored( $request );
		$after  = match ( $request['change'] ) {
			'publish'  => $this->definitions->upcoming( $stored ),
			'rollback' => $this->revisions->get( $stored->id, (int) $request['revision'] ) ?? throw Rejection::because( 'invalid_reference', 'revision' ),
			'resume'   => $this->revisions->get( $stored->id, (int) $stored->published_revision ) ?? throw Rejection::because( 'invalid_reference', 'change' ),
			default    => null,
		};

		return QuoteRoute::respond( DefinitionsView::impact( $this->impact->page( $stored->key, $after, (int) $request['cursor'], ImpactReport::PAGE, $request['basis'] ) ) );
	}

	private function publish( WP_REST_Request $request ): WP_REST_Response {
		return $this->show( $this->publisher->publish( $this->stored( $request )->key, (int) $request['lockVersion'], self::expected( $request ) ) );
	}

	private function roll_back( WP_REST_Request $request ): WP_REST_Response {
		$stored = $this->stored( $request );

		// Only a definition without any revision has no published one, and it has nothing to go back to either.
		return $this->show( $this->publisher->rollback( $stored->key, (int) $request['lockVersion'], self::expected( $request ) ?? 0, (int) $request['toRevision'] ) );
	}

	private function history( WP_REST_Request $request ): WP_REST_Response {
		$stored = $this->stored( $request );

		return QuoteRoute::respond( array( 'items' => DefinitionsView::revisions( $this->revisions->history( $stored->id ), $stored->published_revision ) ) );
	}

	/** Also of a damaged one: its text can be all that is left. */
	private function revision( WP_REST_Request $request ): WP_REST_Response {
		$revision = (int) $request['revision'];
		$row      = $this->revisions->texts( array( $this->stored( $request )->key => $revision ) );
		$row      = reset( $row );

		if ( false === $row ) {
			return self::not_found( __( 'There is no such revision.', 'casoware-custom-choices' ) );
		}

		return QuoteRoute::respond(
			array(
				'revision' => $revision,
				'document' => (string) $row['document'],
				'damaged'  => hash( 'sha256', (string) $row['document'] ) !== $row['content_hash'],
			)
		);
	}

	private function preview( WP_REST_Request $request ): WP_REST_Response {
		$role = (string) $request['role'];

		if ( '' !== $role && ! wp_roles()->is_role( $role ) ) {
			throw Rejection::because( 'malformed_input', 'role' );
		}

		return QuoteRoute::respond(
			$this->quotes->preview(
				$this->definitions->upcoming( $this->stored( $request ), self::document( $request ) ),
				(int) $request['hostId'],
				$request['variationId'],
				(array) $request['attributes'],
				(int) $request['quantity'],
				$request['selection'],
				$role
			)
		);
	}

	private function show( StoredDefinition $stored, int $status = 200 ): WP_REST_Response {
		return QuoteRoute::respond( DefinitionsView::definition( DefinitionState::of( $this->revisions, $stored )[0] ), $status );
	}

	/**
	 * @throws UnknownDefinition When there is none with the key in the path.
	 */
	private function stored( WP_REST_Request $request ): StoredDefinition {
		return $this->definitions->find( (string) $request['key'] ) ?? throw new UnknownDefinition();
	}

	/**
	 * @param Closure(WP_REST_Request): WP_REST_Response $work
	 * @param array<string, array<string, mixed>>        $args
	 */
	private function route( string $path, string $method, Closure $work, array $args = array() ): void {
		register_rest_route(
			QuoteRoute::NAMESPACE,
			self::BASE . $path,
			array(
				'methods'             => $method,
				'callback'            => fn( WP_REST_Request $request ): WP_REST_Response => $this->answer( $request, $work ),
				'permission_callback' => array( $this, 'allow' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * @param Closure(WP_REST_Request): WP_REST_Response $work
	 */
	private function answer( WP_REST_Request $request, Closure $work ): WP_REST_Response {
		try {
			return $work( $request );
		} catch ( UnknownDefinition ) {
			return self::not_found( __( 'There is no such definition.', 'casoware-custom-choices' ) );
		} catch ( UnfitProducts $refusal ) {
			return DefinitionsAnswer::unfit( $refusal );
		} catch ( InUse $refusal ) {
			return DefinitionsAnswer::refuse( 'in_use', $this->user_of( $refusal ), 409 );
		} catch ( Refused $refusal ) {
			return 'stale_revision' === $refusal->error->value ? $this->stale( $request, Rejection::from( $refusal ) ) : DefinitionsAnswer::because( Rejection::from( $refusal ) );
		} catch ( StorageFailure $failure ) {
			return $this->failed( $request, $failure );
		} catch ( Throwable $error ) {
			$refusal = Rejection::from( $error );

			if ( 'commit_failed' === $refusal->code() ) {
				self::log( $error );
			}

			// What keeps a stored text from being published is no error of the request.
			$is_stored = ! $error instanceof Rejection && 1 === preg_match( '#/(publish|rollback|status)$#D', $request->get_route() );

			return DefinitionsAnswer::because( $refusal, $is_stored && 'commit_failed' !== $refusal->code() ? 422 : null );
		}
	}

	/** Says what happened since the author has seen the definition. */
	private function stale( WP_REST_Request $request, Rejection $refusal ): WP_REST_Response {
		$stored  = $this->definitions->find( (string) $request['key'] );
		$message = match ( true ) {
			null === $stored                                          => __( 'There is no such definition.', 'casoware-custom-choices' ),
			null === $request['lockVersion']                          => __( 'A definition was published, paused or changed since this report began. Start it again.', 'casoware-custom-choices' ),
			(int) $request['lockVersion'] !== $stored->lock_version   => self::changed( $stored ),
			$request->has_param( 'expectedRevision' ) && self::expected( $request ) !== $stored->published_revision => null === $stored->published_revision
				? __( 'Nothing of this definition is published yet. Load it again before you go on.', 'casoware-custom-choices' )
				/* translators: %d: number of a revision. */
				: sprintf( __( 'Revision %d is published now, which is not the one that you have seen. Load the definition again before you go on.', 'casoware-custom-choices' ), $stored->published_revision ),
			default                                                   => DefinitionsText::status( $stored->status->value ) . ' ' . __( 'This is not possible now.', 'casoware-custom-choices' ),
		};

		$answer = DefinitionsAnswer::because( $refusal );
		$data   = $answer->get_data();

		$data['message']              = $message;
		$data['issues'][0]['message'] = $message;
		$answer->set_data( $data );

		return $answer;
	}

	private static function changed( StoredDefinition $stored ): string {
		$name = DefinitionsView::user( $stored->updated_by );
		$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $stored->updated_at->getTimestamp() );

		return '' === $name
			/* translators: %s: date and time. */
			? sprintf( __( 'The definition was changed on %s, after you loaded it. Load it again before you go on.', 'casoware-custom-choices' ), $when )
			/* translators: 1: name of a user, 2: date and time. */
			: sprintf( __( '%1$s changed the definition on %2$s, after you loaded it. Load it again before you go on.', 'casoware-custom-choices' ), $name, $when );
	}

	/** A damaged revision looks like a failure of the database, but its owner can do something about it. */
	private function failed( WP_REST_Request $request, StorageFailure $failure ): WP_REST_Response {
		self::log( $failure );

		$stored    = $this->definitions->find( (string) $request['key'] );
		$revisions = array_filter( array( $stored?->published_revision, (int) ( $request['toRevision'] ?? $request['revision'] ) ) );

		foreach ( null === $stored ? array() : $revisions as $revision ) {
			$row = $this->revisions->texts( array( $stored->key => $revision ) )[ $stored->key ] ?? null;

			if ( null !== $row && hash( 'sha256', (string) $row['document'] ) !== $row['content_hash'] ) {
				/* translators: %d: number of a revision. */
				return DefinitionsAnswer::refuse( 'damaged', sprintf( __( 'Revision %d was changed in the database and cannot be used any more. Publish the draft, or go back to another revision.', 'casoware-custom-choices' ), $revision ), 409 );
			}
		}

		return DefinitionsAnswer::because( Rejection::from( $failure ) );
	}

	private function user_of( InUse $refusal ): string {
		if ( null === $refusal->host_id ) {
			return __( 'The definition is in an open cart. Pause it, and move it to the trash when the cart is gone.', 'casoware-custom-choices' );
		}

		$name = html_entity_decode( (string) get_post_field( 'post_title', $refusal->host_id, 'raw' ), ENT_QUOTES, 'UTF-8' );

		/* translators: %s: name of a product. */
		return sprintf( __( 'The definition is published for the product "%s". Pause it first, or change its targets.', 'casoware-custom-choices' ), $name );
	}

	private static function not_found( string $message ): WP_REST_Response {
		return DefinitionsAnswer::refuse( 'not_found', $message, 404 );
	}

	private static function log( Throwable $error ): void {
		wc_get_logger()->error( $error->getMessage(), array( 'source' => 'casoware-custom-choices' ) );
	}

	/** One line of text. Signs such as `<` stay; whoever shows it escapes it. */
	private static function title( WP_REST_Request $request ): string {
		return trim( (string) preg_replace( '/[\p{C}\p{Z}\s]+/u', ' ', wp_check_invalid_utf8( (string) $request['title'] ) ) );
	}

	private static function document( WP_REST_Request $request ): string {
		$document = (string) $request['document'];

		if ( strlen( $document ) > self::MAX_DOCUMENT ) {
			throw Rejection::because( 'limit_exceeded' );
		}

		return $document;
	}

	/** Null says that nothing was published. Leaving it out says nothing, and WordPress cannot tell the two apart. */
	private static function expected( WP_REST_Request $request ): ?int {
		if ( ! $request->has_param( 'expectedRevision' ) ) {
			throw Rejection::because( 'malformed_input', 'expectedRevision' );
		}

		return null === $request['expectedRevision'] ? null : (int) $request['expectedRevision'];
	}

	private static function filled( mixed $text ): ?string {
		$text = trim( (string) $text );

		return '' === $text ? null : $text;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function integer( string $description, bool $is_required = false, int $minimum = 1 ): array {
		return array(
			'description' => $description,
			'type'        => 'integer',
			'minimum'     => $minimum,
			'required'    => $is_required,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function text( string $description, bool $is_required = false ): array {
		return array(
			'description' => $description,
			'type'        => 'string',
			'required'    => $is_required,
		);
	}

	/**
	 * @param list<string> $values
	 * @return array<string, mixed>
	 */
	private static function choice( string $description, array $values, bool $is_required = false ): array {
		return array(
			'description' => $description,
			'type'        => 'string',
			'enum'        => $values,
			'required'    => $is_required,
		);
	}
}
