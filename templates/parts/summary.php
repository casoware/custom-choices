<?php
/**
 * What the product costs with all choices, and what the shopper has to know about that. The script writes the same
 * elements after each change.
 *
 * The form does not show the lines. They are here for a theme that wants them; the script does not write them again.
 *
 * @var array{summary: array{lines: list<array{path: string, label: string, name: string, units: int|null, price: string, notes: list<string>}>, total: string, suffix: string, title: string, notes: list<string>}|null} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-summary" data-cwchoice-summary<?php echo null === $view['summary'] ? ' hidden' : ''; ?>>
	<p class="cwchoice-total">
		<span data-cwchoice-title><?php echo esc_html( $view['summary']['title'] ?? __( 'Subtotal', 'casoware-custom-choices' ) ); ?></span>
		<strong data-cwchoice-total><?php echo esc_html( $view['summary']['total'] ?? '' ); ?></strong>
		<small data-cwchoice-suffix><?php echo esc_html( $view['summary']['suffix'] ?? '' ); ?></small>
	</p>
	<div class="cwchoice-notes" data-cwchoice-notes>
		<?php foreach ( $view['summary']['notes'] ?? array() as $cwchoice_note ) : ?>
			<p><?php echo esc_html( $cwchoice_note ); ?></p>
		<?php endforeach; ?>
	</div>
</div>
