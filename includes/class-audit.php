<?php
/**
 * Durable, queryable audit trail for every consequential action the plugin
 * takes: testing orders created and paid, shipping labels pulled, customer
 * COA emails sent (store-side and GSA-side), and consent captured.
 *
 * Backed by a dedicated non-autoloaded option holding a capped ring buffer,
 * newest last, and mirrored to the WooCommerce logger. Kept intentionally
 * simple (no custom table / migration) so it is safe to install and uninstall.
 * Every entry records who, what, and when; payloads are reduced to
 * non-sensitive identifiers before storage.
 *
 * @package GoldStandardAnalyticsForWooCommerce
 */

namespace GoldStandardAnalytics\WooCommerce;

defined( 'ABSPATH' ) || exit;

final class Audit {

	const OPTION   = 'goldstan_audit_log';
	const MAX_ROWS = 2000;

	/**
	 * Append one entry. Context values are cast to scalars and truncated so
	 * the log can never accumulate PII blobs or unbounded payloads.
	 *
	 * @param string $event   Stable event slug, e.g. 'order.created'.
	 * @param array  $context Small map of non-sensitive identifiers.
	 */
	public static function record( $event, array $context = array() ) {
		$entry = array(
			'ts'      => gmdate( 'c' ),
			'event'   => sanitize_key( (string) $event ),
			'actor'   => self::actor(),
			'context' => self::reduce_context( $context ),
		);

		$log   = get_option( self::OPTION, array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = $entry;
		if ( count( $log ) > self::MAX_ROWS ) {
			$log = array_slice( $log, -self::MAX_ROWS );
		}
		update_option( self::OPTION, $log, false );

		// Mirror to WooCommerce logs for operators who tail those.
		if ( class_exists( '\\GoldStandardAnalytics\\WooCommerce\\Logger' ) ) {
			$logger = new Logger();
			$logger->info( 'audit:' . $entry['event'], $entry['context'] );
		}
	}

	/**
	 * @return array[] Entries, newest first.
	 */
	public static function entries( $limit = 200 ) {
		$log   = get_option( self::OPTION, array() );
		$log   = is_array( $log ) ? array_reverse( $log ) : array();
		$limit = absint( $limit );
		return $limit > 0 ? array_slice( $log, 0, $limit ) : $log;
	}

	public static function clear() {
		update_option( self::OPTION, array(), false );
	}

	/**
	 * CSV of the whole audit trail for the merchant's own records. Streamed
	 * to their browser; contains only the reduced identifiers stored here.
	 */
	public static function to_csv( $handle ) {
		self::put_row( $handle, array( 'timestamp', 'event', 'actor', 'context' ) );
		foreach ( self::entries( 0 ) as $entry ) {
			self::put_row(
				$handle,
				array(
					isset( $entry['ts'] ) ? (string) $entry['ts'] : '',
					isset( $entry['event'] ) ? (string) $entry['event'] : '',
					isset( $entry['actor'] ) ? (string) $entry['actor'] : '',
					wp_json_encode( isset( $entry['context'] ) ? $entry['context'] : array() ),
				)
			);
		}
	}

	/**
	 * fputcsv with all optional args passed explicitly, so PHP 8.4 (which
	 * deprecates the implicit $escape) stays quiet while remaining valid on
	 * PHP 7.4+.
	 */
	private static function put_row( $handle, array $row ) {
		fputcsv( $handle, array_map( array( __CLASS__, 'csv_safe' ), $row ), ',', '"', '\\' );
	}

	/**
	 * Neutralize spreadsheet formula injection: a cell whose first character
	 * is one a spreadsheet treats as a formula (= + - @ tab CR) is prefixed
	 * with an apostrophe so Excel / Sheets / LibreOffice render it as text.
	 */
	public static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	private static function actor() {
		if ( function_exists( 'wp_get_current_user' ) ) {
			$user = wp_get_current_user();
			if ( $user && $user->exists() ) {
				return 'user:' . $user->user_login;
			}
		}
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return 'cron';
		}
		return 'system';
	}

	/**
	 * Reduce a context map to short scalars. Email addresses are recorded as
	 * a stable non-reversible hash prefix rather than in the clear, so the
	 * trail can prove "an email was sent to this recipient" without storing
	 * the address itself.
	 */
	private static function reduce_context( array $context ) {
		$out = array();
		foreach ( $context as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( 'email' === $key || 'recipient' === $key ) {
				$out[ $key ] = 'sha256:' . substr( hash( 'sha256', strtolower( trim( (string) $value ) ) ), 0, 16 );
				continue;
			}
			if ( is_bool( $value ) ) {
				$out[ $key ] = $value ? 'true' : 'false';
			} elseif ( is_scalar( $value ) ) {
				$out[ $key ] = mb_substr( (string) $value, 0, 200 );
			} elseif ( is_array( $value ) ) {
				$out[ $key ] = mb_substr( wp_json_encode( $value ), 0, 200 );
			}
		}
		return $out;
	}
}
