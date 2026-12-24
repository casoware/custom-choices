<?php
/**
 * One of several options, as a list.
 *
 * @var array{
 *     id: string, path: string, name: string, state: string, label: string, help: string, required: bool, enabled: bool, reason: string, error: string,
 *     options: list<array{id: string, label: string, help: string, image: string, price: string, enabled: bool, reason: string, selected: bool, asks: list<array<string, mixed>>}>
 * } $view
 */

declare( strict_types=1 );

use Casoware\CustomChoices\Storefront\Template;

defined( 'ABSPATH' ) || exit;

?>
<div class="cwchoice-field cwchoice-field--select" data-cwchoice-control="<?php echo esc_attr( $view['path'] ); ?>" data-cwchoice-state="<?php echo esc_attr( $view['state'] ); ?>">
	<label for="<?php echo esc_attr( $view['id'] ); ?>"><?php Template::render( 'parts/label', $view ); ?></label>
	<select id="<?php echo esc_attr( $view['id'] ); ?>" name="<?php echo esc_attr( $view['name'] ); ?>" data-cwchoice-input aria-describedby="<?php echo esc_attr( "{$view['id']}-help {$view['id']}-reason {$view['id']}-error" ); ?>"<?php echo $view['required'] ? ' aria-required="true"' : ''; ?><?php echo '' === $view['error'] ? '' : ' aria-invalid="true"'; ?><?php disabled( ! $view['enabled'] ); ?>>
		<option value=""><?php echo $view['required'] ? esc_html__( 'Please choose', 'casoware-custom-choices' ) : esc_html__( 'No choice', 'casoware-custom-choices' ); ?></option>
		<?php foreach ( $view['options'] as $cwchoice_option ) : ?>
			<option value="<?php echo esc_attr( $cwchoice_option['id'] ); ?>"<?php selected( $cwchoice_option['selected'] ); ?><?php disabled( ! $cwchoice_option['enabled'] && ! $cwchoice_option['selected'] ); ?>>
				<?php
				echo esc_html( $cwchoice_option['label'] );
				echo esc_html( '' === $cwchoice_option['price'] ? '' : " ({$cwchoice_option['price']})" );
				echo esc_html( '' === $cwchoice_option['reason'] ? '' : " – {$cwchoice_option['reason']}" );
				?>
			</option>
		<?php endforeach; ?>
	</select>
	<?php
	Template::render( 'parts/foot', $view );

	foreach ( $view['options'] as $cwchoice_option ) {
		Template::render(
			'parts/asks',
			array(
				'key'  => $cwchoice_option['id'],
				'asks' => $cwchoice_option['asks'],
			)
		);
	}
	?>
</div>
