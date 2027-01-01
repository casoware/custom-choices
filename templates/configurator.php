<?php
/**
 * The choices of a product, inside the add form of WooCommerce.
 *
 * Copy this file to casoware-custom-choices/configurator.php in a theme to change it. Keep the names of the fields and
 * every attribute that starts with "data-cwchoice".
 *
 * @var array{
 *     id: string, product: int, config: array<string, mixed>, hidden: array<string, string>, stock: string,
 *     message: array{id: string, errors: list<array{message: string, target: string}>, notice: string},
 *     changes: array{id: string, order: string, texts: list<string>}|null,
 *     fields: list<array<string, mixed>>, removed: list<array{path: string, text: string}>,
 *     numbers: list<array{path: string, text: string}>,
 *     summary: array{lines: list<array<string, mixed>>, total: string, suffix: string, title: string, notes: list<string>}|null
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<div id="<?php echo esc_attr( $view['id'] ); ?>" class="cwchoice-configurator" data-cwchoice-configurator data-cwchoice-product="<?php echo esc_attr( (string) $view['product'] ); ?>" data-cwchoice-config="<?php echo esc_attr( (string) wp_json_encode( $view['config'] ) ); ?>">
	<p class="stock out-of-stock cwchoice-stock" data-cwchoice-stock<?php echo '' === $view['stock'] ? ' hidden' : ''; ?>><?php echo esc_html( $view['stock'] ); ?></p>
	<?php
	if ( null !== $view['changes'] ) {
		Template::render( 'parts/changes', $view['changes'] );
	}

	Template::render( 'parts/messages', $view['message'] );
	?>
	<div hidden data-cwchoice-hidden>
		<?php foreach ( $view['hidden'] as $cwchoice_name => $cwchoice_value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $cwchoice_name ); ?>" value="<?php echo esc_attr( $cwchoice_value ); ?>">
		<?php endforeach; ?>
	</div>
	<?php Template::render( 'parts/removed', array_intersect_key( $view, array_flip( array( 'removed', 'numbers' ) ) ) ); ?>
	<div class="cwchoice-fields" data-cwchoice-fields>
		<?php
		foreach ( $view['fields'] as $cwchoice_field ) {
			Template::render( "fields/{$cwchoice_field['template']}", $cwchoice_field );
		}
		?>
	</div>
	<?php Template::render( 'parts/summary', array( 'summary' => $view['summary'] ) ); ?>
	<div class="cwchoice-status" data-cwchoice-status></div>
	<p class="screen-reader-text cwchoice-live" role="status" data-cwchoice-live></p>
</div>
