<?php
/**
 * What belongs to a chosen product: how many, whether it stays when the main product goes, and questions about it.
 *
 * @var array{
 *     about?: string, chosen: bool, fields: list<array<string, mixed>>, own: string,
 *     units: array{id: string, name: string, value: string, text: string, per: string, min: int, max: int, step: int}|null,
 *     independent: array{id: string, name: string, checked: bool}|null
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

$cwchoice_units = $view['units'];
$cwchoice_own   = $view['independent'];

?>
<div class="cwchoice-details"<?php echo isset( $view['about'] ) ? ' role="group" aria-labelledby="' . esc_attr( $view['about'] ) . '"' : ''; ?>>
	<?php if ( null !== $cwchoice_units && $cwchoice_units['min'] >= $cwchoice_units['max'] ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $cwchoice_units['name'] ); ?>" value="<?php echo esc_attr( $cwchoice_units['value'] ); ?>">
		<?php if ( '' !== $cwchoice_units['text'] ) : ?>
			<p class="cwchoice-hint"><?php echo esc_html( $cwchoice_units['text'] ); ?></p>
		<?php endif; ?>
	<?php elseif ( null !== $cwchoice_units ) : ?>
		<p class="cwchoice-units" data-cwchoice-units>
			<label for="<?php echo esc_attr( $cwchoice_units['id'] ); ?>"><?php echo 'host' === $cwchoice_units['per'] ? esc_html__( 'Quantity for each main product', 'casoware-custom-choices' ) : esc_html__( 'Quantity in total', 'casoware-custom-choices' ); ?></label>
			<input type="number" id="<?php echo esc_attr( $cwchoice_units['id'] ); ?>" name="<?php echo esc_attr( $cwchoice_units['name'] ); ?>" value="<?php echo esc_attr( $cwchoice_units['value'] ); ?>" min="<?php echo esc_attr( (string) ( $cwchoice_units['min'] > 0 ? $cwchoice_units['min'] : $cwchoice_units['step'] ) ); ?>" max="<?php echo esc_attr( (string) $cwchoice_units['max'] ); ?>" step="<?php echo esc_attr( (string) $cwchoice_units['step'] ); ?>" inputmode="numeric">
		</p>
	<?php endif; ?>
	<?php if ( null !== $cwchoice_own ) : ?>
		<input type="hidden" name="<?php echo esc_attr( $cwchoice_own['name'] ); ?>" value="0">
		<label class="cwchoice-choice" for="<?php echo esc_attr( $cwchoice_own['id'] ); ?>">
			<input type="checkbox" id="<?php echo esc_attr( $cwchoice_own['id'] ); ?>" name="<?php echo esc_attr( $cwchoice_own['name'] ); ?>" value="1" aria-describedby="<?php echo esc_attr( $cwchoice_own['id'] ); ?>-hint"<?php checked( $cwchoice_own['checked'] ); ?>>
			<span class="cwchoice-choice__name"><?php esc_html_e( 'Add as an item of its own', 'casoware-custom-choices' ); ?></span>
		</label>
		<p class="cwchoice-hint" id="<?php echo esc_attr( $cwchoice_own['id'] ); ?>-hint"><?php echo esc_html( $view['own'] ); ?></p>
	<?php elseif ( '' !== $view['own'] ) : ?>
		<p class="cwchoice-hint"><?php echo esc_html( $view['own'] ); ?></p>
	<?php endif; ?>
	<?php
	foreach ( $view['fields'] as $cwchoice_field ) {
		Template::render( "fields/{$cwchoice_field['template']}", $cwchoice_field );
	}
	?>
</div>
