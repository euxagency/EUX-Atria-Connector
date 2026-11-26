<?php
/**
 * Loyalty signup form.
 *
 * Override by copying to yourtheme/atria-connector/loyalty/signup-form.php.
 *
 * @var array $args {
 *     @type array  $fields          Form fields, keyed by customer field, in woocommerce_form_field() format.
 *     @type array  $values          Field values, keyed by customer field.
 *     @type string $field_prefix    Prefix for the field names.
 *     @type string $nonce_action    Nonce action.
 *     @type string $nonce_field     Nonce field name.
 *     @type string $submit_field    Submit field name.
 *     @type string $honeypot_field  Honeypot field name.
 * }
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public/partials
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<?php // The woocommerce class gives the form WooCommerce's field styles, also when the shortcode is on a non-shop page. ?>
<div class="woocommerce atria-connector-loyalty atria-connector-loyalty--signup">
	<h2><?php esc_html_e( 'Join our loyalty program', 'atria-connector' ); ?></h2>
	<p><?php esc_html_e( 'Sign up to earn points on every purchase.', 'atria-connector' ); ?></p>

	<?php wc_print_notices(); ?>

	<form method="post" class="atria-connector-loyalty__form woocommerce-form" novalidate>
		<?php
		foreach ( $args['fields'] as $atria_connector_key => $atria_connector_field ) {
			$atria_connector_value = isset( $args['values'][ $atria_connector_key ] ) ? $args['values'][ $atria_connector_key ] : '';
			woocommerce_form_field( $args['field_prefix'] . $atria_connector_key, $atria_connector_field, $atria_connector_value );
		}
		?>

		<?php // Honeypot: hidden from people, left empty. ?>
		<p class="atria-connector-loyalty__hp" aria-hidden="true">
			<label for="<?php echo esc_attr( $args['honeypot_field'] ); ?>"><?php esc_html_e( 'Leave this field empty', 'atria-connector' ); ?></label>
			<input type="text" id="<?php echo esc_attr( $args['honeypot_field'] ); ?>" name="<?php echo esc_attr( $args['honeypot_field'] ); ?>" value="" tabindex="-1" autocomplete="off">
		</p>

		<?php wp_nonce_field( $args['nonce_action'], $args['nonce_field'] ); ?>

		<p class="form-row">
			<button type="submit" class="button woocommerce-button" name="<?php echo esc_attr( $args['submit_field'] ); ?>" value="1">
				<?php esc_html_e( 'Join now', 'atria-connector' ); ?>
			</button>
		</p>
	</form>
</div>
