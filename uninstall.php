<?php
/**
 * WCDE Uninstall — runs ONLY when the plugin is deleted (not deactivated) from the Plugins screen.
 *
 * Behavior is controlled by the 'wcde_uninstall_mode' option, set in advance via
 * Products -> Discount Engine -> Actions -> "Uninstall behavior":
 *   keep_all      (default) — do nothing. Safest; nothing is lost if reinstalled later.
 *   keep_data     — the inverse of keep_settings: reset Engine/Display settings and license, but
 *                   keep batch data, backups, and managed discounts untouched.
 *   keep_settings — remove batch/backup data but keep Engine/Display settings and license.
 *   clean         — remove everything: tables, options, product meta, and backup files.
 *
 * Self-contained: does not depend on the plugin's classes being loaded, since WordPress does not
 * guarantee that at uninstall time. Uses $wpdb and core functions directly.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { exit; }

global $wpdb;

// Every variable here lives at file scope, which is global scope — hence the prefix on each one.
$wcde_mode = get_option( 'wcde_uninstall_mode', 'keep_all' );
if ( ! in_array( $wcde_mode, array( 'keep_all', 'keep_data', 'keep_settings', 'clean' ), true ) ) {
	$wcde_mode = 'keep_all';
}

if ( 'keep_all' === $wcde_mode ) {
	return; // Deliberately do nothing.
}

if ( 'keep_data' === $wcde_mode ) {
	// Inverse of 'keep_settings': settings/license/bookkeeping options are cleared, but the batch
	// tables, product meta, and backup files are left completely untouched — deliberately does NOT
	// delete 'wcde_batch_db_version' since the tables it tracks still exist (unlike 'clean', which
	// drops them).
	$wcde_options = array(
		'wcde_settings',
		'wcde_display_settings',
		'wcde_license_key',
		'wcde_license_status',
		'wcde_cron_schedule',
		'wcde_last_cron',
		'wcde_uninstall_mode',
	);
	foreach ( $wcde_options as $wcde_option ) {
		delete_option( $wcde_option );
	}
	wp_clear_scheduled_hook( 'wcde_cron_reconcile' );
	return;
}

/* ---- Shared: removed in BOTH 'keep_settings' and 'clean' ---- */

// Every table this plugin creates. Keep in step with WCDE_Batch_Store::install() and
// WCDE_Reports_Rollup::install() — a table added there and not listed here survives an uninstall
// that promised to remove everything.
$wcde_tables = array(
	$wpdb->prefix . 'wcde_batches',
	$wpdb->prefix . 'wcde_consumption',
	$wpdb->prefix . 'wcde_waste_log',
	$wpdb->prefix . 'wcde_daily_summary',
	$wpdb->prefix . 'wcde_summary_dirty_days',
);
foreach ( $wcde_tables as $wcde_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping this plugin's own tables is the whole point of an uninstall; there is no core API for it.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wcde_table ) );
}

// Per-product meta this plugin owns.
$wcde_product_meta_keys = array(
	'_wcde_managed',
	'_wcde_managed_price',
	'_wcde_cap',
	'_wcde_plan',
	'_wcde_expiry_type',
	'_wcde_regular_snapshot',
);
foreach ( $wcde_product_meta_keys as $wcde_meta_key ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one bulk delete per meta key; delete_post_meta_by_key() would fire per-post hooks on a plugin that is being removed.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s", $wcde_meta_key ) );
}

// Backup files (wp-content/uploads/wcde-backups/).
$wcde_upload_dir = wp_upload_dir();
$wcde_backup_dir = trailingslashit( $wcde_upload_dir['basedir'] ) . 'wcde-backups';
if ( is_dir( $wcde_backup_dir ) ) {
	foreach ( (array) glob( $wcde_backup_dir . '/*' ) as $wcde_file ) {
		if ( is_file( $wcde_file ) ) { wp_delete_file( $wcde_file ); }
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- uninstall runs without an initialised WP_Filesystem; the directory is this plugin's own and already emptied by wp_delete_file() above.
	@rmdir( $wcde_backup_dir );
}

// Scheduled cron events (deactivation normally clears these, but be thorough).
foreach ( array( 'wcde_cron_reconcile', 'wcde_cron_license_check', 'wcde_cron_rollup_reporting', 'wcde_cron_email_summary' ) as $wcde_hook ) {
	wp_clear_scheduled_hook( $wcde_hook );
}

/* ---- 'clean' ONLY: also remove settings, license, and bookkeeping options ---- */

if ( 'clean' === $wcde_mode ) {
	$wcde_options = array(
		'wcde_settings',
		'wcde_display_settings',
		'wcde_license_key',
		'wcde_license_status',
		'wcde_license_detail',
		'wcde_license_checked_at',
		'wcde_license_fail_count',
		'wcde_cron_schedule',
		'wcde_last_cron',
		'wcde_batch_db_version',
		'wcde_rollup_db_version',
		'wcde_waste_tracking_since',
		'wcde_review_prompt',
		'wcde_review_since',
		'wcde_email_summary_enabled',
		'wcde_email_summary_frequency',
		'wcde_email_summary_weekday',
		'wcde_email_summary_monthday',
		'wcde_email_summary_time',
		'wcde_email_summary_to',
		'wcde_email_summary_metrics',
		'wcde_email_summary_ranking_metrics',
		'wcde_email_summary_include_overview',
		'wcde_email_summary_include_rankings',
		'wcde_uninstall_mode',
	);
	foreach ( $wcde_options as $wcde_option ) {
		delete_option( $wcde_option );
	}

	// Per-admin reporting preferences (remembered date range, Rankings sort/direction).
	foreach ( array( 'wcde_reports_range', 'wcde_rankings_range', 'wcde_rankings_sort', 'wcde_rankings_dir' ) as $wcde_user_meta ) {
		delete_metadata( 'user', 0, $wcde_user_meta, '', true );
	}
}

/* 'keep_settings' stops here: wcde_settings, wcde_display_settings, wcde_license_key/status,
   wcde_cron_schedule, and wcde_uninstall_mode itself are left in place so reinstalling the
   plugin restores the same configuration and license without re-entering anything. */
