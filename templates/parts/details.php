<?php
/**
 * What belongs to a chosen product: how many, whether it stays when the main product goes, and questions about it.
 *
 * @var array{
 *     chosen: bool, fields: list<array<string, mixed>>,
 *     units: array{id: string, name: string, value: string, per: string, min: int, max: int, step: int}|null,
 *     independent: array{id: string, name: string, checked: bool}|null
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

$cwchoice_units = $view['units'];
$cwchoice_own   = $view['independent'];

?>
<div class="cwchoice-details">
	<?php if ( null !== $cwchoice_units && $cwchoice_units['min'] >= $cwchoice_units['max'] ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $cwchoice_units['name'] ); ?>" value="<?php echo esc_attr( $cwchoice_units['value'] ); ?>">
	<?php elseif ( null !== $cwchoice_units ) : ?>
		<p class="cwchoice-units" data-cwchoice-units>
			<label for="<?php echo esc_attr( $cwchoice_units['id'] ); ?>"><?php echo 'host' === $cwchoice_units['per'] ? esc_html__( 'Quantity for each product', 'casoware-custom-choices' ) : esc_html__( 'Quantity', 'casoware-custom-choices' ); ?></label>
			<input type="number" id="<?php echo esc_attr( $cwchoice_units['id'] ); ?>" name="<?php echo esc_attr( $cwchoice_units['name'] ); ?>" value="<?php echo esc_attr( $cwchoice_units['value'] ); ?>" min="<?php echo esc_attr( (string) ( $cwchoice_units['min'] > 0 ? $cwchoice_units['min'] : $cwchoice_units['step'] ) ); ?>" max="<?php echo esc_attr( (string) $cwchoice_units['max'] ); ?>" step="<?php echo esc_attr( (string) $cwchoice_units['step'] ); ?>" inputmode="numeric">
		</p>
	<?php endif; ?>
	<?php if ( null !== $cwchoice_own ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $cwchoice_own['name'] ); ?>" value="0">
		<label class="cwchoice-choice" for="<?php echo esc_attr( $cwchoice_own['id'] ); ?>">
			<input type="checkbox" id="<?php echo esc_attr( $cwchoice_own['id'] ); ?>" name="<?php echo esc_attr( $cwchoice_own['name'] ); ?>" value="1"<?php checked( $cwchoice_own['checked'] ); ?>>
			<span class="cwchoice-choice__name"><?php esc_html_e( 'Add as an item of its own', 'casoware-custom-choices' ); ?></span>
		</label>
	<?php endif; ?>
	<?php
	foreach ( $view['fields'] as $cwchoice_field ) {
		Template::render( "fields/{$cwchoice_field['template']}", $cwchoice_field );
	}
	?>
</div>
