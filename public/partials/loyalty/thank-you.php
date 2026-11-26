<?php
/**
 * Loyalty thank you, shown in place of the form after an AJAX submission.
 *
 * Override by copying to yourtheme/atria-connector/loyalty/thank-you.php.
 *
 * @var array $args {
 *     @type string[] $messages  The success message(s).
 * }
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public/partials
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="atria-connector-loyalty atria-connector-loyalty--thank-you">
	<div class="woocommerce-message" role="alert">
		<?php foreach ( $args['messages'] as $atria_connector_message ) : ?>
			<p><?php echo wp_kses_post( $atria_connector_message ); ?></p>
		<?php endforeach; ?>
	</div>
</div>
