<?php
/**
 * Loyalty signup needs a log in (guest signups are off).
 *
 * Override by copying to yourtheme/atria-connector/loyalty/login-required.php.
 *
 * @var array $args {
 *     @type string $login_url  The My Account (log in) url.
 * }
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public/partials
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="atria-connector-loyalty atria-connector-loyalty--login">
	<h2><?php esc_html_e( 'Join our loyalty program', 'atria-connector' ); ?></h2>
	<p>
		<?php
		printf(
			/* translators: %s: log in url. */
			wp_kses_post( __( 'Please <a href="%s">log in or create an account</a> to join our loyalty program.', 'atria-connector' ) ),
			esc_url( $args['login_url'] )
		);
		?>
	</p>
</div>
