<?php
/**
 * Attributes of a product that comes with a choice, such as its color. They are closed until that choice is made.
 *
 * @var array{key: string, asks: list<array{id: string, name: string, label: string, product: string, chosen: bool, value: string, values: list<array{value: string, label: string}>}>} $view
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( array() === $view['asks'] ) {
	return;
}

$cwchoice_products = array();

foreach ( $view['asks'] as $cwchoice_ask ) {
	$cwchoice_products[ $cwchoice_ask['product'] ][] = $cwchoice_ask;
}

foreach ( $cwchoice_products as $cwchoice_product => $cwchoice_asks ) :
	?>
	<fieldset class="cwchoice-asks" data-cwchoice-for="<?php echo esc_attr( $view['key'] ); ?>"<?php echo $cwchoice_asks[0]['chosen'] ? '' : ' hidden disabled'; ?>>
		<legend class="<?php echo count( $cwchoice_products ) > 1 ? 'cwchoice-asks__product' : 'screen-reader-text'; ?>"><?php echo esc_html( (string) $cwchoice_product ); ?></legend>
		<?php foreach ( $cwchoice_asks as $cwchoice_ask ) : ?>
			<p class="cwchoice-ask">
				<label for="<?php echo esc_attr( $cwchoice_ask['id'] ); ?>"><?php echo esc_html( $cwchoice_ask['label'] ); ?></label>
				<select id="<?php echo esc_attr( $cwchoice_ask['id'] ); ?>" name="<?php echo esc_attr( $cwchoice_ask['name'] ); ?>" aria-required="true">
					<option value=""><?php esc_html_e( 'Please choose', 'casoware-custom-choices' ); ?></option>
					<?php foreach ( $cwchoice_ask['values'] as $cwchoice_value ) : ?>
						<option value="<?php echo esc_attr( $cwchoice_value['value'] ); ?>"<?php selected( $cwchoice_value['value'], $cwchoice_ask['value'] ); ?>><?php echo esc_html( $cwchoice_value['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
		<?php endforeach; ?>
	</fieldset>
<?php endforeach; ?>
