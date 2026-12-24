<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

use Casoware\CustomChoices\Engine\IssueCode;
use RuntimeException;

/** Imported data does not have the form that it must have. The message is for the log; the reason is for texts. */
final class Unreadable extends RuntimeException {
	/**
	 * @param string $reason   Short name, see Admin\ImportText.
	 * @param string $property Where in the data, such as `[0].options[1].price`. Never its value.
	 */
	public function __construct(
		public readonly string $reason,
		public readonly string $property = '',
		public readonly ?int $row = null,
		public readonly IssueCode $error = IssueCode::MalformedSource,
	) {
		parent::__construct( "$reason at \"$property\"" . ( null === $row ? '' : " in row $row" ) );
	}

	/**
	 * @throws self Always.
	 */
	public static function because( string $reason, string $property = '', ?int $row = null, IssueCode $error = IssueCode::MalformedSource ): never {
		throw new self( $reason, $property, $row, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carries data; whoever shows it escapes it.
	}
}
