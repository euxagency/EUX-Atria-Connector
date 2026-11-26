<?php
/**
 * Plugin logger.
 *
 * @link       http://eux.com.au
 * @since      2.0.0
 *
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 */

/**
 * Writes to the WooCommerce log under the atria-connector source (WooCommerce -> Status -> Logs).
 *
 * @since      2.0.0
 * @package    Atria_Connector
 * @subpackage Atria_Connector/includes
 * @author     Samee Chow <samee@eux.com.au>
 */
class Atria_Connector_Logger {

	const SOURCE = 'atria-connector';

	/**
	 * Log an error.
	 *
	 * @since    2.0.0
	 * @param    string $message  Message.
	 * @param    array  $context  Data to keep with the entry, e.g. array( 'response' => $result ).
	 *                            The WC log viewer shows it under "Additional context", collapsed.
	 */
	public static function error( $message, $context = array() ) {
		self::log( 'error', $message, $context );
	}

	/**
	 * Log a warning.
	 *
	 * @since    2.0.0
	 * @param    string $message  Message.
	 * @param    array  $context  Data to keep with the entry (shown collapsed).
	 */
	public static function warning( $message, $context = array() ) {
		self::log( 'warning', $message, $context );
	}

	/**
	 * Log an informational message.
	 *
	 * @since    2.0.0
	 * @param    string $message  Message.
	 * @param    array  $context  Data to keep with the entry (shown collapsed).
	 */
	public static function info( $message, $context = array() ) {
		self::log( 'info', $message, $context );
	}

	/**
	 * Log a debug message.
	 *
	 * @since    2.0.0
	 * @param    string $message  Message.
	 * @param    array  $context  Data to keep with the entry (shown collapsed).
	 */
	public static function debug( $message, $context = array() ) {
		self::log( 'debug', $message, $context );
	}

	/**
	 * Write a scrubbed message to the WC log, with any data as context.
	 *
	 * The message stays one line. The WC log viewer (WooCommerce > Status > Logs) shows the context
	 * under a collapsed "Additional context", pretty printed when expanded.
	 *
	 * @since    2.0.0
	 * @param    string $level    PSR-3 log level.
	 * @param    string $message  Message.
	 * @param    array  $context  Data to keep with the entry.
	 */
	private static function log( $level, $message, $context = array() ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$context = is_array( $context ) ? self::scrub_data( $context ) : array();

		wc_get_logger()->log( $level, self::scrub( (string) $message ), array_merge( $context, array( 'source' => self::SOURCE ) ) );
	}

	/**
	 * Scrub every string in some data (e.g. an API response), keeping its shape.
	 *
	 * @since    2.1.0
	 * @param    mixed $data  Data.
	 * @return   mixed
	 */
	private static function scrub_data( $data ) {
		if ( is_array( $data ) ) {
			return array_map( array( __CLASS__, 'scrub_data' ), $data );
		}

		return is_string( $data ) ? self::scrub( $data ) : $data;
	}

	/**
     * Srub sensitive information (e.g. credentials, token, etc.).
	 *
	 * @since    2.0.0
	 * @param    string $message  Message.
	 * @return   string
	 */
	private static function scrub( $message ) {
		$patterns = array(
			// Access tokens.
			'/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/' => '[token]',
			// Supabase keys, Woo consumer keys and secrets.
			'/\b(sb_publishable|sb_secret|ck|cs)_[A-Za-z0-9_]+/'   => '[key]',
			// Webhook URLs carry a secret token in the path.
			'#(/functions/v1/hook/)[A-Za-z0-9]+#'                 => '$1[token]',
		);

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $message );
	}
}
