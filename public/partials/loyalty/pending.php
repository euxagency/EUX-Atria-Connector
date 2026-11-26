<?php
/**
 * Loyalty signup pending: submitted, still being synced to Atria. Logged-in customers only.
 *
 * Override by copying to yourtheme/atria-connector/loyalty/pending.php.
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public/partials
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="atria-connector-loyalty atria-connector-loyalty--pending">
	<?php wc_print_notices(); ?>
	<h2><?php esc_html_e( 'You\'re signed up!', 'atria-connector' ); ?></h2>
	<p><?php esc_html_e( 'We\'re setting up your membership. Your barcode and points will appear here shortly.', 'atria-connector' ); ?></p>
</div>
