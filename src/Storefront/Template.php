<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

/**
 * The markup of the form. A theme replaces a template with a file of the same name in `casoware-custom-choices/`.
 */
final class Template {
	/**
	 * @param string               $name Below templates/, such as `fields/select`.
	 * @param array<string, mixed> $view What the template shows, as described at its top.
	 */
	public static function render( string $name, array $view ): void {
		$theme = locate_template( "casoware-custom-choices/$name.php" );
		$file  = '' === $theme ? dirname( CWCHOICE_FILE ) . "/templates/$name.php" : $theme;

		if ( is_file( $file ) ) {
			// The template sees $view and nothing else.
			( static function ( string $file, array $view ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
				require $file;
			} )( $file, $view );
		}
	}
}
