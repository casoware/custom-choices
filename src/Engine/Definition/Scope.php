<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Definition;

use Casoware\CustomChoices\Engine\Catalog\HostProfile;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use stdClass;

/**
 * The part of a definition that says for which hosts it is in force. It is small enough to be kept beside the
 * document, so that nobody has to read a document that does not concern the host.
 */
final readonly class Scope {
	/** From narrow to wide. The first that fits a target is its width. */
	private const VARIATION = 0;
	private const PRODUCT   = 1;
	private const TERM      = 2;
	private const TYPE      = 3;
	private const STORE     = 4;

	/**
	 * @param string       $id       Of the definition.
	 * @param list<Target> $include
	 * @param list<Target> $exclude
	 * @param string|null  $replaces ID of the wider definition that this one replaces.
	 */
	public function __construct(
		public string $id,
		public int $revision,
		public int $priority,
		public array $include,
		public array $exclude,
		public ?string $replaces,
	) {}

	/**
	 * Read a scope, or the scope of a document whose other parts nobody can read any more.
	 *
	 * @throws InvalidInput When it does not say which hosts it means.
	 */
	public static function from_json( string $json ): self {
		$data = Json::decode( $json, null, DefinitionReader::MAX_DEPTH );

		return $data instanceof stdClass ? ( new DefinitionReader( NodeKinds::built_in() ) )->scope( $data ) : InvalidInput::refuse( IssueCode::MalformedInput );
	}

	/** In the form of the document. */
	public function to_json(): string {
		$scope = array(
			'id'       => $this->id,
			'revision' => $this->revision,
			'priority' => $this->priority,
			'targets'  => array(
				'include' => array_map( static fn( Target $target ): object => $target->to_data(), $this->include ),
				'exclude' => array_map( static fn( Target $target ): object => $target->to_data(), $this->exclude ),
			),
		);

		return Json::canonical( null === $this->replaces ? $scope : $scope + array( 'replaces' => $this->replaces ) );
	}

	/**
	 * How narrow the narrowest target is that names the host: the smaller, the narrower. Null when the definition does
	 * not apply. An exclusion wins over everything.
	 */
	public function width( HostProfile $host ): ?int {
		foreach ( $this->exclude as $target ) {
			if ( $target->names( $host ) ) {
				return null;
			}
		}

		$widths = array();

		foreach ( $this->include as $target ) {
			if ( $target->names( $host ) ) {
				$widths[] = match ( true ) {
					null !== $target->variation_id                      => self::VARIATION,
					null !== $target->product_id                        => self::PRODUCT,
					null !== $target->category || null !== $target->tag => self::TERM,
					null !== $target->product_type                      => self::TYPE,
					default                                             => self::STORE,
				};
			}
		}

		return array() === $widths ? null : min( $widths );
	}

	/**
	 * The only product that the definition can apply to. Null when there can be others.
	 */
	public function only_product(): ?int {
		$products = array_unique( array_map( static fn( Target $target ): ?int => $target->product_id, $this->include ) );

		return 1 === count( $products ) ? reset( $products ) : null;
	}
}
