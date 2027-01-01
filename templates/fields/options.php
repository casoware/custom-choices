<?php
/**
 * Options to choose one or several of, all in view: radio buttons, checkboxes, and swatches and images in a grid.
 *
 * The label is always there as text, because a color or an image alone says nothing to many people. Short options stand
 * in columns that are "columns" characters wide; with 0, each has a row.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     type: 'radio'|'checkboxes'|'multiselect'|'swatch'|'images', multiple: bool, is_empty: bool, limits: string, columns: int,
 *     options: list<array{key: string, id: string, label: string, help: string, color: string, image: string, price: string, enabled: bool, reason: string, selected: bool, asks: list<array<string, mixed>>}>
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

$cwchoice_input = $view['multiple'] ? 'checkbox' : 'radio';
$cwchoice_grid  = in_array( $view['type'], array( 'swatch', 'images' ), true );

$cwchoice_columns = ! $cwchoice_grid && $view['columns'] > 0;

?>
<fieldset id="<?php echo esc_attr( $view['id'] ); ?>" class="cwchoice-field cwchoice-field--options cwchoice-field--<?php echo esc_attr( $view['type'] ); ?>" tabindex="-1" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>" aria-describedby="<?php echo esc_attr( "{$view['id']}-hint {$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php echo $view['multiple'] ? '' : ' role="radiogroup"'; ?><?php echo ! $view['multiple'] && $view['required'] ? ' aria-required="true"' : ''; ?><?php echo ! $view['multiple'] && '' !== $view['error'] ? ' aria-invalid="true"' : ''; ?><?php disabled( ! $view['enabled'] ); ?>>
	<legend><?php Template::render( 'parts/label', $view ); ?></legend>
	<?php
	// Above the options, because the list can be long.
	Template::render( 'parts/hint', array( 'price' => '' ) + $view );
	Template::render( 'parts/foot', $view );
	?>
	<div class="cwchoice-options<?php echo $cwchoice_grid ? ' cwchoice-options--grid' : ( $cwchoice_columns ? ' cwchoice-options--columns' : '' ); ?>"<?php echo ! $cwchoice_columns ? '' : ' style="--cwchoice-column:' . esc_attr( (string) $view['columns'] ) . '"'; ?>>
		<?php if ( ! $view['multiple'] && ! $view['required'] ) : ?>
			<div class="cwchoice-option">
				<label class="cwchoice-choice">
					<input type="radio" name="<?php echo esc_attr( $view['name'] ); ?>" value="" data-cwchoice-input<?php checked( $view['is_empty'] ); ?>>
					<span class="cwchoice-choice__name"><?php esc_html_e( 'No choice', 'casoware-custom-choices' ); ?></span>
				</label>
			</div>
		<?php endif; ?>
		<?php foreach ( $view['options'] as $cwchoice_option ) : ?>
			<div class="cwchoice-option">
				<label class="cwchoice-choice" for="<?php echo esc_attr( $cwchoice_option['id'] ); ?>">
					<input type="<?php echo esc_attr( $cwchoice_input ); ?>" id="<?php echo esc_attr( $cwchoice_option['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>" value="<?php echo esc_attr( $cwchoice_option['key'] ); ?>" data-cwchoice-input aria-describedby="<?php echo esc_attr( "{$cwchoice_option['id']}-note" ); ?>"<?php echo $view['multiple'] && '' !== $view['error'] ? ' aria-invalid="true"' : ''; ?><?php checked( $cwchoice_option['selected'] ); ?><?php disabled( ! $cwchoice_option['enabled'] && ! $cwchoice_option['selected'] ); ?>>
					<?php if ( '' !== $cwchoice_option['color'] ) : ?>
						<span class="cwchoice-color" style="background-color:<?php echo esc_attr( $cwchoice_option['color'] ); ?>"></span>
					<?php endif; ?>
					<?php echo wp_kses_post( $cwchoice_option['image'] ); ?>
					<span class="cwchoice-choice__name"><?php echo esc_html( $cwchoice_option['label'] ); ?></span>
					<?php if ( '' !== $cwchoice_option['price'] ) : ?>
						<span class="cwchoice-price"><?php echo esc_html( $cwchoice_option['price'] ); ?></span>
					<?php endif; ?>
				</label>
				<?php if ( '' !== $cwchoice_option['help'] . $cwchoice_option['reason'] ) : ?>
					<div id="<?php echo esc_attr( $cwchoice_option['id'] ); ?>-note">
						<?php if ( '' !== $cwchoice_option['help'] ) : ?>
							<p class="cwchoice-help"><?php echo esc_html( $cwchoice_option['help'] ); ?></p>
						<?php endif; ?>
						<?php if ( '' !== $cwchoice_option['reason'] ) : ?>
							<p class="cwchoice-reason"><?php echo esc_html( $cwchoice_option['reason'] ); ?></p>
						<?php endif; ?>
					</div>
				<?php endif; ?>
				<?php
				if ( ! $cwchoice_grid ) {
					Template::render( 'parts/asks', $cwchoice_option );
				}
				?>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
	foreach ( $cwchoice_grid ? $view['options'] : array() as $cwchoice_option ) {
		Template::render( 'parts/asks', $cwchoice_option );
	}
	?>
</fieldset>
