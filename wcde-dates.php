<?php
/**
 * WCDE Dates — shared, timezone-aware day-count helper for pricing, batch storage, stock
 * filtering, and order consumption.
 *
 * "Today" is resolved against the WordPress site's configured timezone (wp_timezone()), not PHP's
 * process default (often UTC on the host), so a discount tier's day boundary lands on the date the
 * store owner actually sees in Settings -> General, not the server's.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class WCDE_Dates {

	/**
	 * Whole days from today (site timezone) until $date, after shifting $date by $grace days.
	 * Positive = deadline still in the future (or today); negative = already past.
	 *
	 * @param string $date  'Y-m-d'.
	 * @param int    $grace Days to shift the deadline by (same sign convention as bb_grace/ub_grace).
	 */
	public static function days_until( $date, $grace = 0 ) {
		$tz       = wp_timezone();
		$deadline = ( new DateTime( $date, $tz ) )->modify( ( $grace >= 0 ? '+' : '' ) . (int) $grace . ' days' );
		$today    = new DateTime( 'today', $tz );
		return (int) $today->diff( $deadline )->format( '%r%a' );
	}

	/**
	 * Shifts a 'Y-m-d' calendar date by $days (either sign) and returns the result as 'Y-m-d'.
	 * Pure calendar-date arithmetic -- no time-of-day component, so unlike days_until() this needs
	 * no site-timezone lookup; adding/subtracting whole days from a date-only string is unambiguous
	 * regardless of timezone. Used to turn a batch's raw printed expiry_date into its actual
	 * grace-adjusted sellable-deadline date (or vice versa, to widen a reporting query's date bounds
	 * by the largest configured grace so it can't miss a row whose printed date and real deadline
	 * fall on opposite sides of the requested period).
	 */
	public static function shift_date( $date, $days ) {
		return gmdate( 'Y-m-d', strtotime( $date . ' ' . ( $days >= 0 ? '+' : '' ) . (int) $days . ' days' ) );
	}
}
