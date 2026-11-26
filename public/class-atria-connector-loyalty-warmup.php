<?php
/**
 * Loyalty member lookup warm-up.
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 */

/**
 * Looks a logged-in member up in Atria in the background.
 *
 * On the first front-end page a logged-in customer views without a cached lookup (just logged in,
 * or back on a remembered login), the page sends one background request that does the lookup.
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/public
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Loyalty_Warmup {

	/**
	 * AJAX action and nonce action for the background lookup.
	 */
	const AJAX_ACTION = ATRIA_CONNECTOR_OPTION_PREFIX . 'warm_member';

	/**
	 * Register the hooks.
	 *
	 * @since    2.0.0
	 */
	public function register_hooks() {
		add_action( 'wp_footer', array( $this, 'print_warm_script' ) );

		// Logged-in customers only: the lookup is always for the customer making the request.
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_warm' ) );
	}

	/**
	 * Whether the current visitor's lookup should be warmed.
	 *
	 * @since    2.0.0
	 * @return   bool
	 */
	private function should_warm() {
		if ( ! is_user_logged_in() || ! Atria_Connector_Supabase::is_connected() ) {
			return false;
		}

		$settings = Atria_Connector_Supabase::get_account_settings();

		return ! empty( $settings['loyalty_enabled'] ) && Atria_Connector_Loyalty_Members::needs_warm( get_current_user_id() );
	}

	/**
	 * Print the background request on the page, when the member has no cached lookup.
	 *
	 * @since    2.0.0
	 */
	public function print_warm_script() {
		if ( ! $this->should_warm() ) {
			return;
		}

		$body = wp_json_encode(
			array(
				'action'      => self::AJAX_ACTION,
				'_ajax_nonce' => wp_create_nonce( self::AJAX_ACTION ),
			)
		);

		wp_print_inline_script_tag(
			'( function () {' .
				'if ( ! window.fetch ) { return; }' .
				'fetch( ' . wp_json_encode( admin_url( 'admin-ajax.php' ) ) . ', {' .
					'method: "POST", credentials: "same-origin", keepalive: true,' .
					'body: new URLSearchParams( ' . $body . ' )' .
				'} ).catch( function () {} );' .
			'} )();'
		);
	}

	/**
	 * Look the logged-in member up (the background request).
	 *
	 * @since    2.0.0
	 */
	public function handle_warm() {
		check_ajax_referer( self::AJAX_ACTION );

		if ( $this->should_warm() ) {
			Atria_Connector_Loyalty_Members::get( wp_get_current_user() );
		}

		wp_send_json_success();
	}
}
