<?php
/**
 * Products to choose from: one of them, several, or a single one that is taken or not.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     input: 'checkbox'|'radio', multiple: bool, is_empty: bool, limits: string, incentive: string, count: string, filled: int,
 *     products: list<array{id: string, key: string, name: string, label: string, image: string, price: string, instead: string, checked: bool, enabled: bool, reason: string, asks: list<array<string, mixed>>, details: array<string, mixed>|null}>,
 *     details: array<string, mixed>|null
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<fieldset id="<?php echo esc_attr( $view['id'] ); ?>" class="cwchoice-field cwchoice-field--slot" tabindex="-1" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>" aria-describedby="<?php echo esc_attr( "{$view['id']}-incentive {$view['id']}-hint {$view['id']}-count {$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php disabled( ! $view['enabled'] ); ?>>
	<legend><?php Template::render( 'parts/label', array( 'optional' => ! $view['required'] ) + $view ); ?></legend>
	<?php if ( '' !== $view['incentive'] ) : ?>
		<p class="cwchoice-incentive" id="<?php echo esc_attr( $view['id'] ); ?>-incentive"><?php echo esc_html( $view['incentive'] ); ?></p>
	<?php endif; ?>
	<?php Template::render( 'parts/hint', array( 'price' => '' ) + $view ); ?>
	<?php if ( '' !== $view['count'] ) : ?>
		<p class="cwchoice-count" id="<?php echo esc_attr( $view['id'] ); ?>-count" data-cwchoice-count="<?php echo esc_attr( $view['count'] ); ?>"><?php echo esc_html( str_replace( '%s', (string) $view['filled'], $view['count'] ) ); ?></p>
	<?php endif; ?>
	<?php if ( 'radio' === $view['input'] && ! $view['required'] ) : ?>
		<label class="cwchoice-choice">
			<input type="radio" name="<?php echo esc_attr( $view['name'] ); ?>" value=""<?php checked( $view['is_empty'] ); ?>>
			<span class="cwchoice-choice__name"><?php esc_html_e( 'None', 'casoware-custom-choices' ); ?></span>
		</label>
	<?php endif; ?>
	<?php foreach ( $view['products'] as $cwchoice_product ) : ?>
		<div class="cwchoice-product">
			<label class="cwchoice-choice" for="<?php echo esc_attr( $cwchoice_product['id'] ); ?>">
				<input type="<?php echo esc_attr( $view['input'] ); ?>" id="<?php echo esc_attr( $cwchoice_product['id'] ); ?>" name="<?php echo esc_attr( $cwchoice_product['name'] ); ?>" value="<?php echo esc_attr( $cwchoice_product['key'] ); ?>" data-cwchoice-input<?php checked( $cwchoice_product['checked'] ); ?><?php disabled( ! $cwchoice_product['enabled'] && ! $cwchoice_product['checked'] ); ?>>
				<?php echo wp_kses_post( $cwchoice_product['image'] ); ?>
				<span class="cwchoice-choice__name" id="<?php echo esc_attr( $cwchoice_product['id'] ); ?>-name"><?php echo esc_html( $cwchoice_product['label'] ); ?></span>
				<span class="cwchoice-price"><?php echo esc_html( $cwchoice_product['price'] ); ?></span>
				<?php if ( '' !== $cwchoice_product['instead'] ) : ?>
					<span class="cwchoice-hint"><?php echo esc_html( $cwchoice_product['instead'] ); ?></span>
				<?php endif; ?>
			</label>
			<?php if ( '' !== $cwchoice_product['reason'] ) : ?>
				<p class="cwchoice-reason"><?php echo esc_html( $cwchoice_product['reason'] ); ?></p>
			<?php endif; ?>
			<?php
			Template::render( 'parts/asks', $cwchoice_product );

			if ( null !== $cwchoice_product['details'] ) {
				Template::render( 'parts/details', array( 'about' => "{$cwchoice_product['id']}-name" ) + $cwchoice_product['details'] );
			}
			?>
		</div>
	<?php endforeach; ?>
	<?php
	if ( null !== $view['details'] ) {
		Template::render( 'parts/details', $view['details'] );
	}

	Template::render( 'parts/foot', $view );
	?>
</fieldset>
