<?php
/**
 * Cleanup engine and admin screen.
 *
 * Only tables from a fixed catalogue are touched. Entries cleaned by age or
 * by key have one fixed column; if it is missing or has an unexpected type,
 * the entry is skipped. Entries of type "truncate" have no date column and
 * only run when the option allow_truncate is on. Tables of plugins that are
 * not active are shown, never cleaned.
 *
 * @package axolotl-safe-db-log-cleanup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main class.
 */
class Axolotl_SDLC_Cleanup {

	const MENU_SLUG    = 'axolotl-safe-db-log-cleanup';
	const CAPABILITY   = 'manage_options';
	const SETTINGS_KEY = 'axsdlc_settings';
	const RESULTS_KEY  = 'axsdlc_results';
	const PREVIEW_KEY  = 'axsdlc_preview_';
	const CRON_HOOK    = 'axsdlc_cron';

	const RETENTION_ALL = 0;
	const ALLOWED_DAYS  = array( 0, 3, 7, 15, 30 );

	/** Option names of version 1.x (medienvirus-safe-db-log-cleanup). */
	const LEGACY_SETTINGS = 'mv_safe_db_cleanup_settings';
	const LEGACY_CRON     = 'mv_safe_db_cleanup_cron_hook';

	/** @var self|null */
	private static $instance = null;

	/** @var string */
	private $hook_suffix = '';

	/** @var bool When true, nothing is deleted – rows are only counted. */
	private $dry_run = false;

	/**
	 * Singleton.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hooks.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'menu_icon_style' ) );
		add_action( 'admin_init', array( $this, 'maybe_migrate' ) );
		add_action( 'admin_notices', array( $this, 'notice_legacy_active' ) );
		add_action( 'admin_post_axsdlc_run', array( $this, 'handle_manual_cleanup_request' ) );
		add_action( 'admin_post_axsdlc_save_settings', array( $this, 'handle_settings_request' ) );
		add_action( 'admin_post_axsdlc_save_tables', array( $this, 'handle_tables_request' ) );
		add_action( 'admin_post_axsdlc_preview', array( $this, 'handle_preview_request' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled_cleanup' ) );
	}

	/* ============================================================
	 * Activation, deactivation, migration from 1.x
	 * ============================================================ */

	/**
	 * Activation: take over the settings of version 1.x and schedule the cron.
	 */
	public static function activate() {
		$self = self::instance();
		$self->maybe_migrate();
		$self->schedule_next_event();
	}

	/**
	 * Deactivation: remove the scheduled event.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Copies the settings of the former plugin "medienvirus-safe-db-log-cleanup"
	 * once. The old options are left untouched.
	 */
	public function maybe_migrate() {
		if ( false !== get_option( self::SETTINGS_KEY, false ) ) {
			return;
		}
		$legacy = get_option( self::LEGACY_SETTINGS, false );
		if ( ! is_array( $legacy ) ) {
			return;
		}
		add_option( self::SETTINGS_KEY, $legacy, '', false );
		wp_clear_scheduled_hook( self::LEGACY_CRON );
		$this->schedule_next_event();
	}

	/**
	 * Warn when version 1.x is still active next to this plugin.
	 */
	public function notice_legacy_active() {
		if ( ! current_user_can( self::CAPABILITY ) || ! class_exists( 'Medienvirus_Safe_DB_Log_Cleanup', false ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'The old version of Safe DB Log Cleanup is still active. Its settings have been taken over – please deactivate and delete the old version so the cleanup does not run twice.', 'axolotl-safe-db-log-cleanup' ) . '</p></div>';
	}

	/* ============================================================
	 * Menu and assets
	 * ============================================================ */

	/**
	 * Menu entry.
	 */
	public function register_admin_page() {
		$file = AXSDLC_DIR . 'assets/menu-icon.png';
		$icon = file_exists( $file )
			? add_query_arg( 'v', (int) filemtime( $file ), AXSDLC_URL . 'assets/menu-icon.png' )
			: 'dashicons-database';

		$this->hook_suffix = add_menu_page(
			__( 'Safe DB Log Cleanup', 'axolotl-safe-db-log-cleanup' ),
			__( 'Log Cleanup', 'axolotl-safe-db-log-cleanup' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_admin_page' ),
			$icon,
			58
		);
	}

	/**
	 * Size of the menu icon on every admin screen.
	 */
	public function menu_icon_style() {
		wp_register_style( 'axsdlc-menu', false, array(), AXSDLC_VERSION );
		wp_enqueue_style( 'axsdlc-menu' );
		wp_add_inline_style( 'axsdlc-menu', '#adminmenu #toplevel_page_' . self::MENU_SLUG . ' .wp-menu-image img{display:block;width:28px;height:16px;padding:9px 0 0 5px;box-sizing:content-box;}' );
	}

	/**
	 * CSS and JS on the plugin screen only.
	 *
	 * @param string $hook Current admin screen.
	 */
	public function enqueue_assets( $hook ) {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}
		wp_enqueue_style( 'axsdlc-admin', AXSDLC_URL . 'assets/admin.css', array(), AXSDLC_VERSION );
		wp_enqueue_script( 'axsdlc-admin', AXSDLC_URL . 'assets/admin.js', array(), AXSDLC_VERSION, true );
		wp_localize_script(
			'axsdlc-admin',
			'axsdlcAdmin',
			array(
				'needBackup' => __( 'Please confirm first that a current, checked database backup exists.', 'axolotl-safe-db-log-cleanup' ),
				'confirmRun' => __( 'Last safety check: only continue if you have just checked that a current database backup exists and can be restored. The entries switched on in the "Tables" tab will now be cleaned.', 'axolotl-safe-db-log-cleanup' ),
				'retention'  => __( 'Retention:', 'axolotl-safe-db-log-cleanup' ),
				'confirmEnd' => __( 'Really start now?', 'axolotl-safe-db-log-cleanup' ),
			)
		);
	}

	/* ============================================================
	 * Settings
	 * ============================================================ */

	/**
	 * Settings with defaults.
	 *
	 * @return array
	 */
	public function get_settings() {
		$defaults = array(
			'retention_days'    => 30,
			'scheduler_enabled' => 0,
			'schedule_every'    => 1,
			'schedule_time'     => '03:30',
			'tasks'             => array(),
			'allow_truncate'    => 0,
		);

		$settings = get_option( self::SETTINGS_KEY, array() );
		$settings = wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );

		$settings['retention_days']    = $this->sanitize_retention_days( $settings['retention_days'] );
		$settings['scheduler_enabled'] = empty( $settings['scheduler_enabled'] ) ? 0 : 1;
		$settings['schedule_every']    = $this->sanitize_schedule_every( $settings['schedule_every'] );
		$settings['schedule_time']     = $this->sanitize_schedule_time( $settings['schedule_time'] );
		$settings['allow_truncate']    = empty( $settings['allow_truncate'] ) ? 0 : 1;

		$tasks = array();
		foreach ( (array) $settings['tasks'] as $id => $on ) {
			$tasks[ sanitize_key( $id ) ] = empty( $on ) ? 0 : 1;
		}
		$settings['tasks'] = $tasks;

		return $settings;
	}

	/**
	 * Retention in days, limited to the allowed values.
	 *
	 * @param mixed $days Raw value.
	 * @return int
	 */
	public function sanitize_retention_days( $days ) {
		$days = (int) $days;
		return in_array( $days, self::allowed_days(), true ) ? $days : 30;
	}

	/**
	 * Allowed retention values. The fixed presets are always included; the
	 * filter "axsdlc_allowed_days" can add more (e.g. 60, 90, 365).
	 *
	 * @return int[]
	 */
	public static function allowed_days() {
		$out = array();
		foreach ( (array) apply_filters( 'axsdlc_allowed_days', self::ALLOWED_DAYS ) as $d ) {
			$d = (int) $d;
			if ( $d >= 0 ) {
				$out[ $d ] = $d;
			}
		}
		foreach ( self::ALLOWED_DAYS as $d ) {
			$out[ $d ] = $d;
		}
		return array_values( $out );
	}

	/**
	 * Retention choices value => label, "all" last.
	 *
	 * @return array<int,string>
	 */
	public function retention_choices() {
		$days = self::allowed_days();
		sort( $days );
		$days = array_values( array_diff( $days, array( 0 ) ) );
		$days[] = 0;

		$out = array();
		foreach ( $days as $value ) {
			$out[ $value ] = $this->retention_label( $value );
		}
		return $out;
	}

	/**
	 * Human readable retention.
	 *
	 * @param int $days Days, 0 = delete all.
	 * @return string
	 */
	public function retention_label( $days ) {
		$days = (int) $days;
		if ( self::RETENTION_ALL === $days ) {
			return __( 'Delete all entries (no retention)', 'axolotl-safe-db-log-cleanup' );
		}
		/* translators: %d: number of days */
		return sprintf( _n( 'Keep the last %d day – delete everything older', 'Keep the last %d days – delete everything older', $days, 'axolotl-safe-db-log-cleanup' ), $days );
	}

	/**
	 * Default retention (used by the scheduled run and preselected everywhere).
	 *
	 * @return int
	 */
	public function get_default_retention() {
		$settings = $this->get_settings();
		return $this->sanitize_retention_days( apply_filters( 'axsdlc_default_retention', $settings['retention_days'] ) );
	}

	/**
	 * Interval in days, 1–30.
	 *
	 * @param mixed $days Raw value.
	 * @return int
	 */
	private function sanitize_schedule_every( $days ) {
		return max( 1, min( 30, (int) $days ) );
	}

	/**
	 * Time as HH:MM.
	 *
	 * @param mixed $time Raw value.
	 * @return string
	 */
	private function sanitize_schedule_time( $time ) {
		$time = is_string( $time ) ? trim( $time ) : '';
		return preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time ) ? $time : '03:30';
	}

	/* ============================================================
	 * Database helpers (all identifiers go through %i)
	 * ============================================================ */

	/**
	 * Does the table exist?
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private function table_exists( $table ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live schema check, must not be cached.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		return $found === $table;
	}

	/**
	 * Column type (e.g. "datetime", "bigint(20) unsigned") or false.
	 *
	 * @param string $table  Table.
	 * @param string $column Column.
	 * @return string|false
	 */
	private function column_type( $table, $column ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live schema check, must not be cached.
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( $column ) ), ARRAY_A );
		if ( empty( $row ) ) {
			return false;
		}
		$type = isset( $row['Type'] ) ? $row['Type'] : ( isset( $row['type'] ) ? $row['type'] : '' );
		return strtolower( (string) $type );
	}

	/**
	 * Does the column type fit the mode? Protects against a column of the same
	 * name but a different meaning in another plugin version.
	 *
	 * @param string $type Column type.
	 * @param string $mode Mode.
	 * @return bool
	 */
	private function column_type_matches( $type, $mode ) {
		if ( 'unix' === $mode || 'fk' === $mode ) {
			return (bool) preg_match( '/int/', $type );
		}
		return (bool) preg_match( '/^(datetime|timestamp|date)/', $type );
	}

	/**
	 * Counts rows, optionally with a condition.
	 *
	 * @param string $table Table.
	 * @param string $where Condition built with $wpdb->prepare() in build_where(), or ''.
	 * @return int
	 */
	private function count_rows( $table, $where = '' ) {
		global $wpdb;
		$sql = $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table );
		if ( '' !== $where ) {
			$sql .= ' WHERE ' . $where;
		}
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; the condition comes from build_where(), which uses $wpdb->prepare().
		return (int) $wpdb->get_var( $sql );
	}

	/* ============================================================
	 * Catalogue
	 * ============================================================ */

	/**
	 * Plugins that own tables, with detection.
	 *
	 * @return array
	 */
	private function owners() {
		return array(
			'solid'     => array( 'name' => 'Solid Security', 'classes' => array( 'ITSEC_Core' ), 'files' => array( 'better-wp-security/better-wp-security.php', 'ithemes-security-pro/ithemes-security-pro.php' ) ),
			'as'        => array( 'name' => 'Action Scheduler', 'classes' => array( 'ActionScheduler', 'ActionScheduler_Versions' ) ),
			'woo'       => array( 'name' => 'WooCommerce', 'classes' => array( 'WooCommerce' ), 'files' => array( 'woocommerce/woocommerce.php' ) ),
			'rankmath'  => array( 'name' => 'Rank Math', 'classes' => array( 'RankMath' ), 'files' => array( 'seo-by-rank-math/rank-math.php' ) ),
			'postsmtp'  => array( 'name' => 'Post SMTP', 'classes' => array( 'PostmanOptions' ), 'files' => array( 'post-smtp/postman-smtp.php' ) ),
			'borlabs'   => array( 'name' => 'Borlabs Cookie', 'consts' => array( 'BORLABS_COOKIE_VERSION' ), 'files' => array( 'borlabs-cookie/borlabs-cookie.php' ) ),
			'wpdm'      => array( 'name' => 'WordPress Download Manager', 'consts' => array( 'WPDM_VERSION' ), 'files' => array( 'download-manager/download-manager.php' ) ),
			'dlm'       => array( 'name' => 'Download Monitor', 'consts' => array( 'DLM_VERSION' ), 'classes' => array( 'WP_DLM' ), 'files' => array( 'download-monitor/download-monitor.php' ) ),
			'elementor' => array( 'name' => 'Elementor Pro', 'consts' => array( 'ELEMENTOR_PRO_VERSION' ), 'files' => array( 'elementor-pro/elementor-pro.php' ) ),
			'wpfusion'  => array( 'name' => 'WP Fusion', 'classes' => array( 'WP_Fusion', 'WP_Fusion_Lite' ), 'files' => array( 'wp-fusion/wp-fusion.php', 'wp-fusion-lite/wp-fusion-lite.php' ) ),
			'wprss'     => array( 'name' => 'WP RSS Aggregator', 'consts' => array( 'WPRSS_VERSION' ), 'files' => array( 'wp-rss-aggregator/wp-rss-aggregator.php' ) ),
		);
	}

	/**
	 * Is the plugin that owns a table active? Without owner: yes.
	 *
	 * @param array $owner Owner definition.
	 * @return bool
	 */
	private function owner_active( $owner ) {
		if ( empty( $owner ) || ! is_array( $owner ) ) {
			return true;
		}
		foreach ( isset( $owner['classes'] ) ? (array) $owner['classes'] : array() as $class ) {
			if ( class_exists( $class, false ) ) {
				return true;
			}
		}
		foreach ( isset( $owner['consts'] ) ? (array) $owner['consts'] : array() as $const ) {
			if ( defined( $const ) ) {
				return true;
			}
		}
		$files = isset( $owner['files'] ) ? (array) $owner['files'] : array();
		if ( $files ) {
			if ( ! function_exists( 'is_plugin_active' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			foreach ( $files as $file ) {
				if ( is_plugin_active( $file ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Fixed catalogue.
	 *
	 * Keys: id, owner, table, type (delete_by_age | as_actions | expired_sessions |
	 * orphaned_claims | orphans | truncate), column (one fixed column), mode
	 * (datetime | datetime_gmt | date | unix | fk), default (1 on, 0 off), label, note.
	 *
	 * @return array
	 */
	public function get_plan_catalog() {
		global $wpdb;
		$p = $wpdb->prefix;
		$o = $this->owners();

		$note_consent = __( 'Proof of consent under the GDPR. Only switch on once your retention period is settled.', 'axolotl-safe-db-log-cleanup' );
		$note_stats   = __( 'Counters, not proof of consent. The statistics start again from zero.', 'axolotl-safe-db-log-cleanup' );

		$c = array();

		$c[] = array( 'id' => 'itsec_logs', 'owner' => $o['solid'], 'table' => $p . 'itsec_logs', 'type' => 'delete_by_age', 'column' => 'timestamp', 'mode' => 'datetime', 'default' => 1, 'label' => __( 'Solid Security: log', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'itsec_temp', 'owner' => $o['solid'], 'table' => $p . 'itsec_temp', 'type' => 'delete_by_age', 'column' => 'temp_date_gmt', 'mode' => 'datetime_gmt', 'default' => 1, 'label' => __( 'Solid Security: temporary entries', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'itsec_lockouts', 'owner' => $o['solid'], 'table' => $p . 'itsec_lockouts', 'type' => 'delete_by_age', 'column' => 'lockout_expire_gmt', 'mode' => 'datetime_gmt', 'only_expired' => true, 'default' => 1, 'label' => __( 'Solid Security: expired lockouts', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'itsec_dashboard_events', 'owner' => $o['solid'], 'table' => $p . 'itsec_dashboard_events', 'type' => 'delete_by_age', 'column' => 'event_time', 'mode' => 'datetime', 'default' => 1, 'label' => __( 'Solid Security: dashboard events', 'axolotl-safe-db-log-cleanup' ) );

		$c[] = array( 'id' => 'as_logs', 'owner' => $o['as'], 'table' => $p . 'actionscheduler_logs', 'type' => 'delete_by_age', 'column' => 'log_date_gmt', 'mode' => 'datetime_gmt', 'default' => 1, 'label' => __( 'Action Scheduler: logs', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'as_actions', 'owner' => $o['as'], 'table' => $p . 'actionscheduler_actions', 'type' => 'as_actions', 'column' => 'scheduled_date_gmt', 'mode' => 'datetime_gmt', 'default' => 1, 'label' => __( 'Action Scheduler: completed, failed and canceled actions only', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'as_claims', 'owner' => $o['as'], 'table' => $p . 'actionscheduler_claims', 'type' => 'orphaned_claims', 'column' => 'date_created_gmt', 'mode' => 'datetime_gmt', 'parent' => $p . 'actionscheduler_actions', 'default' => 1, 'label' => __( 'Action Scheduler: orphaned claims (older than 1 hour)', 'axolotl-safe-db-log-cleanup' ) );

		$c[] = array( 'id' => 'wc_sessions', 'owner' => $o['woo'], 'table' => $p . 'woocommerce_sessions', 'type' => 'expired_sessions', 'column' => 'session_expiry', 'mode' => 'unix', 'default' => 1, 'label' => __( 'WooCommerce: expired sessions', 'axolotl-safe-db-log-cleanup' ) );

		$c[] = array( 'id' => 'rm_404', 'owner' => $o['rankmath'], 'table' => $p . 'rank_math_404_logs', 'type' => 'delete_by_age', 'column' => 'accessed', 'mode' => 'datetime', 'default' => 1, 'label' => __( 'Rank Math: 404 log', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'rm_gsc', 'owner' => $o['rankmath'], 'table' => $p . 'rank_math_analytics_gsc', 'type' => 'delete_by_age', 'column' => 'created', 'mode' => 'datetime', 'default' => 0, 'label' => __( 'Rank Math: Search Console history', 'axolotl-safe-db-log-cleanup' ), 'note' => __( 'Analytics data, not a log: the history in Rank Math gets shorter.', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'rm_redirect_cache', 'owner' => $o['rankmath'], 'table' => $p . 'rank_math_redirections_cache', 'type' => 'truncate', 'default' => 1, 'label' => __( 'Rank Math: redirection cache', 'axolotl-safe-db-log-cleanup' ), 'note' => __( 'Rebuilds itself.', 'axolotl-safe-db-log-cleanup' ) );

		$c[] = array( 'id' => 'postsmtp_logs', 'owner' => $o['postsmtp'], 'table' => $p . 'post_smtp_logs', 'type' => 'delete_by_age', 'column' => 'time', 'mode' => 'unix', 'default' => 0, 'label' => __( 'Post SMTP: email log', 'axolotl-safe-db-log-cleanup' ), 'note' => __( 'Proof of sent emails. Only switch on if you do not need it.', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'postsmtp_logmeta', 'owner' => $o['postsmtp'], 'table' => $p . 'post_smtp_logmeta', 'type' => 'orphans', 'column' => 'log_id', 'mode' => 'fk', 'parent' => $p . 'post_smtp_logs', 'parent_column' => 'id', 'default' => 1, 'label' => __( 'Post SMTP: orphaned log meta (without a matching log entry)', 'axolotl-safe-db-log-cleanup' ) );

		$c[] = array( 'id' => 'borlabs_consent_log', 'owner' => $o['borlabs'], 'table' => $p . 'borlabs_cookie_consent_log', 'type' => 'delete_by_age', 'column' => 'stamp', 'mode' => 'datetime', 'default' => 0, 'label' => __( 'Borlabs Cookie: consent log (v2)', 'axolotl-safe-db-log-cleanup' ), 'note' => $note_consent );
		$c[] = array( 'id' => 'borlabs_consent_logs', 'owner' => $o['borlabs'], 'table' => $p . 'borlabs_cookie_consent_logs', 'type' => 'delete_by_age', 'column' => 'stamp', 'mode' => 'datetime', 'default' => 0, 'label' => __( 'Borlabs Cookie: consent log (v3)', 'axolotl-safe-db-log-cleanup' ), 'note' => $note_consent );
		foreach ( array( 'consent_stats_day', 'consent_stats_day_grp', 'consent_stats_hour', 'consent_stats_hour_grp', 'statistics' ) as $t ) {
			$c[] = array( 'id' => 'borlabs_' . $t, 'owner' => $o['borlabs'], 'table' => $p . 'borlabs_cookie_' . $t, 'type' => 'truncate', 'default' => 1, 'label' => __( 'Borlabs Cookie: statistics', 'axolotl-safe-db-log-cleanup' ), 'note' => $note_stats );
		}
		$c[] = array( 'id' => 'borlabs_logs', 'owner' => $o['borlabs'], 'table' => $p . 'borlabs_cookie_logs', 'type' => 'truncate', 'default' => 1, 'label' => __( 'Borlabs Cookie: error and debug log', 'axolotl-safe-db-log-cleanup' ) );

		$c[] = array( 'id' => 'wpdm_stats', 'owner' => $o['wpdm'], 'table' => $p . 'ahm_download_stats', 'type' => 'delete_by_age', 'column' => 'timestamp', 'mode' => 'unix', 'default' => 1, 'label' => __( 'Download Manager: download statistics', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'wpdm_sessions', 'owner' => $o['wpdm'], 'table' => $p . 'ahm_sessions', 'type' => 'expired_sessions', 'column' => 'expire', 'mode' => 'unix', 'default' => 1, 'label' => __( 'Download Manager: expired sessions', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'dlm_reports_log', 'owner' => $o['dlm'], 'table' => $p . 'dlm_reports_log', 'type' => 'delete_by_age', 'column' => 'date', 'mode' => 'date', 'default' => 0, 'label' => __( 'Download Monitor: daily report data', 'axolotl-safe-db-log-cleanup' ), 'note' => __( 'Statistics for the reports in Download Monitor, not a log: the reports get shorter.', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'dlm_download_log', 'owner' => $o['dlm'], 'table' => $p . 'download_log', 'type' => 'delete_by_age', 'column' => 'download_date', 'mode' => 'datetime', 'default' => 1, 'label' => __( 'Download Monitor: download log (legacy)', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'dlm_session', 'owner' => $o['dlm'], 'table' => $p . 'dlm_session', 'type' => 'truncate', 'default' => 1, 'label' => __( 'Download Monitor: sessions', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'elementor_actions_log', 'owner' => $o['elementor'], 'table' => $p . 'e_submissions_actions_log', 'type' => 'delete_by_age', 'column' => 'created_at_gmt', 'mode' => 'datetime_gmt', 'default' => 1, 'label' => __( 'Elementor Pro: form actions log', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'wpfusion_logging', 'owner' => $o['wpfusion'], 'table' => $p . 'wpf_logging', 'type' => 'delete_by_age', 'column' => 'timestamp', 'mode' => 'datetime', 'default' => 1, 'label' => __( 'WP Fusion: log', 'axolotl-safe-db-log-cleanup' ) );
		$c[] = array( 'id' => 'wprss_logs', 'owner' => $o['wprss'], 'table' => $p . 'wprss_logs', 'type' => 'delete_by_age', 'column' => 'date', 'mode' => 'datetime', 'default' => 1, 'label' => __( 'WP RSS Aggregator: log', 'axolotl-safe-db-log-cleanup' ) );

		return $c;
	}

	/**
	 * Plan for a run: catalogue, then the developer filter "axsdlc_plan".
	 * Entries with an unsafe table or column name are dropped.
	 *
	 * @param int $retention_days Retention.
	 * @return array
	 */
	public function get_cleanup_plan( $retention_days ) {
		global $wpdb;
		$retention_days = $this->sanitize_retention_days( $retention_days );
		$plan           = apply_filters( 'axsdlc_plan', $this->get_plan_catalog(), $retention_days );

		$out = array();
		foreach ( (array) $plan as $task ) {
			if ( empty( $task['table'] ) || ! $this->safe_identifier( $task['table'] ) || 0 !== strpos( $task['table'], $wpdb->prefix ) ) {
				continue;
			}
			$task['type']    = isset( $task['type'] ) ? $task['type'] : 'truncate';
			$task['id']      = ! empty( $task['id'] ) ? sanitize_key( $task['id'] ) : sanitize_key( $task['table'] );
			$task['label']   = isset( $task['label'] ) ? (string) $task['label'] : $task['table'];
			$task['default'] = isset( $task['default'] ) ? (int) $task['default'] : 0;
			$task['column']  = isset( $task['column'] ) ? (string) $task['column'] : '';
			$out[]           = $task;
		}
		return $out;
	}

	/**
	 * Only letters, digits and underscores.
	 *
	 * @param string $name Identifier.
	 * @return bool
	 */
	private function safe_identifier( $name ) {
		return is_string( $name ) && (bool) preg_match( '/^[A-Za-z0-9_]+$/', $name );
	}

	/**
	 * Is an entry switched on? Saved choice, otherwise default.
	 *
	 * @param array      $task     Entry.
	 * @param array|null $settings Settings.
	 * @return bool
	 */
	public function task_enabled( $task, $settings = null ) {
		$settings = is_array( $settings ) ? $settings : $this->get_settings();
		if ( isset( $settings['tasks'][ $task['id'] ] ) ) {
			return (bool) $settings['tasks'][ $task['id'] ];
		}
		return ! empty( $task['default'] );
	}

	/* ============================================================
	 * Conditions
	 * ============================================================ */

	/**
	 * Age condition, prepared.
	 *
	 * @param string $column Column.
	 * @param string $mode   Mode.
	 * @param int    $days   Days.
	 * @return string
	 */
	private function age_where( $column, $mode, $days ) {
		global $wpdb;
		$days = (int) $days;
		switch ( $mode ) {
			case 'unix':
				return $wpdb->prepare( '%i < ( UNIX_TIMESTAMP() - %d )', $column, $days * DAY_IN_SECONDS );
			case 'date':
				return $wpdb->prepare( '%i < DATE_SUB( CURDATE(), INTERVAL %d DAY )', $column, $days );
			case 'datetime_gmt':
				return $wpdb->prepare( '%i < DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )', $column, $days );
			default:
				return $wpdb->prepare( '%i < DATE_SUB( NOW(), INTERVAL %d DAY )', $column, $days );
		}
	}

	/**
	 * Checks an entry and returns its prepared condition – or writes a log row
	 * (skipped, off, display only) and returns false.
	 *
	 * @param array $results        Log rows (by reference).
	 * @param array $task           Entry.
	 * @param int   $retention_days Retention.
	 * @param array $settings       Settings.
	 * @param array $extra          Common row data.
	 * @return string|false
	 */
	private function build_where( &$results, $task, $retention_days, $settings, $extra ) {
		global $wpdb;
		$table  = $task['table'];
		$type   = $task['type'];
		$column = $task['column'];
		$mode   = isset( $task['mode'] ) ? $task['mode'] : 'datetime';

		if ( ! $this->table_exists( $table ) ) {
			$this->add_result( $results, $task, 'skipped', 'missing_table', array(), null, $extra );
			return false;
		}

		if ( ! $this->owner_active( isset( $task['owner'] ) ? $task['owner'] : array() ) ) {
			$this->add_result( $results, $task, 'display', 'owner_inactive', array( $extra['owner'] ), 0, array_merge( $extra, array( 'total' => $this->count_rows( $table ) ) ) );
			return false;
		}

		if ( ! $this->task_enabled( $task, $settings ) ) {
			$this->add_result( $results, $task, 'off', 'disabled', array(), 0, array_merge( $extra, array( 'total' => $this->count_rows( $table ) ) ) );
			return false;
		}

		if ( 'truncate' === $type ) {
			if ( empty( $settings['allow_truncate'] ) ) {
				$this->add_result( $results, $task, 'off', 'truncate_off', array(), 0, array_merge( $extra, array( 'total' => $this->count_rows( $table ) ) ) );
				return false;
			}
			return '1=1';
		}

		if ( ! $this->safe_identifier( $column ) ) {
			$this->add_result( $results, $task, 'skipped', 'no_column', array(), null, $extra );
			return false;
		}

		$col_type = $this->column_type( $table, $column );
		if ( false === $col_type ) {
			$this->add_result( $results, $task, 'skipped', 'column_missing', array( $column ), null, $extra );
			return false;
		}
		if ( ! $this->column_type_matches( $col_type, $mode ) ) {
			$expect = ( 'unix' === $mode || 'fk' === $mode ) ? 'number' : 'date';
			$this->add_result( $results, $task, 'skipped', 'column_type', array( $column, $col_type, $expect ), null, $extra );
			return false;
		}

		switch ( $type ) {
			case 'expired_sessions':
				return $wpdb->prepare( '%i < UNIX_TIMESTAMP()', $column );

			case 'as_actions':
				$status = "status IN ('complete','failed','canceled')";
				return ( self::RETENTION_ALL === (int) $retention_days ) ? $status : $status . ' AND ' . $this->age_where( $column, $mode, $retention_days );

			case 'orphaned_claims':
				$parent = isset( $task['parent'] ) ? (string) $task['parent'] : '';
				if ( ! $this->safe_identifier( $parent ) || ! $this->table_exists( $parent ) ) {
					$this->add_result( $results, $task, 'skipped', 'parent_missing', array(), null, $extra );
					return false;
				}
				return $wpdb->prepare( 'claim_id NOT IN ( SELECT claim_id FROM %i WHERE claim_id <> 0 ) AND %i < DATE_SUB( UTC_TIMESTAMP(), INTERVAL 1 HOUR )', $parent, $column );

			case 'orphans':
				$parent     = isset( $task['parent'] ) ? (string) $task['parent'] : '';
				$parent_col = isset( $task['parent_column'] ) ? (string) $task['parent_column'] : '';
				if ( ! $this->safe_identifier( $parent ) || ! $this->safe_identifier( $parent_col ) || ! $this->table_exists( $parent ) || false === $this->column_type( $parent, $parent_col ) ) {
					$this->add_result( $results, $task, 'skipped', 'parent_missing', array(), null, $extra );
					return false;
				}
				return $wpdb->prepare( '%i NOT IN ( SELECT %i FROM %i )', $column, $parent_col, $parent );

			default:
				if ( self::RETENTION_ALL === (int) $retention_days ) {
					// "All": for lockouts still only the expired ones.
					return ! empty( $task['only_expired'] ) ? $this->age_where( $column, $mode, 0 ) : '1=1';
				}
				return $this->age_where( $column, $mode, $retention_days );
		}
	}

	/* ============================================================
	 * Run
	 * ============================================================ */

	/**
	 * Adds a log row. Texts are stored as codes and translated on display.
	 *
	 * @param array    $results Rows (by reference).
	 * @param array    $task    Entry.
	 * @param string   $status  ok | error | preview | display | off | skipped.
	 * @param string   $code    Detail code.
	 * @param array    $args    Detail arguments.
	 * @param int|null $rows    Affected rows.
	 * @param array    $extra   id, column, owner, total.
	 */
	private function add_result( &$results, $task, $status, $code, $args, $rows, $extra ) {
		$results[] = array_merge(
			array(
				'id'     => '',
				'table'  => $task['table'],
				'label'  => $task['label'],
				'status' => $status,
				'code'   => $code,
				'args'   => array_values( (array) $args ),
				'rows'   => null === $rows ? null : (int) $rows,
				'column' => '',
				'total'  => null,
				'owner'  => '',
			),
			$extra
		);
	}

	/**
	 * Counts or deletes for a checked entry.
	 *
	 * @param array  $results Rows (by reference).
	 * @param array  $task    Entry.
	 * @param string $where   Prepared condition from build_where().
	 * @param array  $extra   Common row data.
	 */
	private function execute_task( &$results, $task, $where, $extra ) {
		global $wpdb;

		$table    = $task['table'];
		$truncate = ( 'truncate' === $task['type'] );
		$before   = $this->count_rows( $table );
		$extra    = array_merge( $extra, array( 'total' => $before ) );

		/**
		 * Fires before rows are deleted (also in the preview, with $dry_run true).
		 * The premium add-on saves the affected rows here.
		 *
		 * @param string      $table   Table.
		 * @param string|null $where   Prepared condition, null when the table is emptied.
		 * @param string|null $column  Column.
		 * @param int         $before  Rows before.
		 * @param bool        $dry_run Preview only.
		 * @param string      $label   Entry label.
		 */
		do_action( 'axsdlc_before_delete', $table, $truncate ? null : $where, $truncate ? null : $extra['column'], $before, $this->dry_run, $task['label'] );

		if ( $this->dry_run ) {
			$wpdb->last_error = '';
			$would            = ( '1=1' === $where ) ? $before : $this->count_rows( $table, $where );
			if ( '' !== $wpdb->last_error ) {
				$this->add_result( $results, $task, 'error', 'sql_error', array( $wpdb->last_error ), null, $extra );
				return;
			}
			if ( $truncate ) {
				$this->add_result( $results, $task, 'preview', 'preview_truncate', array( $would, $before ), $would, $extra );
			} else {
				$this->add_result( $results, $task, 'preview', 'preview_delete', array( $extra['column'], $would, $before ), $would, $extra );
			}
			return;
		}

		if ( $truncate ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Emptying a log table of a known plugin is the purpose of this plugin.
			$done = $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
			if ( false === $done ) {
				$this->add_result( $results, $task, 'error', 'sql_error', array( $wpdb->last_error ), null, $extra );
				return;
			}
			$this->add_result( $results, $task, 'ok', 'truncated', array( $before ), $before, $extra );
			return;
		}

		$sql = $wpdb->prepare( 'DELETE FROM %i', $table ) . ' WHERE ' . $where;
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Prepared above; the condition comes from build_where(), which uses $wpdb->prepare().
		$deleted = $wpdb->query( $sql );
		if ( false === $deleted ) {
			$this->add_result( $results, $task, 'error', 'sql_error', array( $wpdb->last_error ), null, $extra );
			return;
		}

		$after = $this->count_rows( $table );
		$this->add_result( $results, $task, 'ok', 'deleted', array( $extra['column'], $before, (int) $deleted, $after ), (int) $deleted, $extra );
	}

	/**
	 * Runs the plan. With $dry_run nothing is changed and nothing is stored
	 * as the last log.
	 *
	 * @param int    $retention_days Retention.
	 * @param string $context        manual | scheduled | preview.
	 * @param bool   $dry_run        Preview.
	 * @return array Log rows.
	 */
	private function run_cleanup( $retention_days, $context = 'manual', $dry_run = false ) {
		$retention_days = $this->sanitize_retention_days( $retention_days );
		$this->dry_run  = (bool) apply_filters( 'axsdlc_dry_run', $dry_run, $context, $retention_days );

		$settings = $this->get_settings();
		$plan     = $this->get_cleanup_plan( $retention_days );
		$results  = array();

		do_action( 'axsdlc_before_run', $retention_days, $context, $this->dry_run, $plan );

		foreach ( $plan as $task ) {
			$extra = array(
				'id'     => $task['id'],
				'column' => 'truncate' === $task['type'] ? '' : $task['column'],
				'owner'  => isset( $task['owner']['name'] ) ? $task['owner']['name'] : '',
			);
			$where = $this->build_where( $results, $task, $retention_days, $settings, $extra );
			if ( false !== $where ) {
				$this->execute_task( $results, $task, $where, $extra );
			}
		}

		$payload = array(
			'retention_days' => $retention_days,
			'context'        => $context,
			'results'        => $results,
			'ran_at'         => time(),
			'dry_run'        => $this->dry_run,
		);

		do_action( 'axsdlc_after_run', $payload );

		if ( ! $this->dry_run ) {
			if ( 'manual' === $context ) {
				set_transient( self::RESULTS_KEY, $payload, 10 * MINUTE_IN_SECONDS );
			} else {
				update_option( self::RESULTS_KEY, $payload, false );
			}
		}

		$this->dry_run = false;
		return $results;
	}

	/**
	 * Preview: what a run with this retention would delete, without changes.
	 *
	 * @param int $retention_days Retention.
	 * @return array
	 */
	public function preview_cleanup( $retention_days ) {
		$retention_days = $this->sanitize_retention_days( $retention_days );
		return array(
			'retention_days' => $retention_days,
			'ran_at'         => time(),
			'dry_run'        => true,
			'results'        => $this->run_cleanup( $retention_days, 'preview', true ),
		);
	}

	/* ============================================================
	 * Cron
	 * ============================================================ */

	/**
	 * Next run as timestamp.
	 *
	 * @param int    $every_days Interval.
	 * @param string $time_hhmm  Time.
	 * @return int
	 */
	private function get_next_timestamp( $every_days, $time_hhmm ) {
		list( $hour, $minute ) = array_map( 'intval', explode( ':', $this->sanitize_schedule_time( $time_hhmm ) ) );

		$now  = new DateTime( 'now', wp_timezone() );
		$next = clone $now;
		$next->setTime( $hour, $minute, 0 );
		if ( $next <= $now ) {
			$next->modify( '+' . $this->sanitize_schedule_every( $every_days ) . ' day' );
		}
		return $next->getTimestamp();
	}

	/**
	 * (Re)schedules the single event.
	 */
	public function schedule_next_event() {
		$settings = $this->get_settings();
		wp_clear_scheduled_hook( self::CRON_HOOK );
		if ( empty( $settings['scheduler_enabled'] ) ) {
			return;
		}
		wp_schedule_single_event( $this->get_next_timestamp( $settings['schedule_every'], $settings['schedule_time'] ), self::CRON_HOOK );
	}

	/**
	 * Cron callback.
	 */
	public function run_scheduled_cleanup() {
		$settings = $this->get_settings();
		if ( empty( $settings['scheduler_enabled'] ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		$this->run_cleanup( $settings['retention_days'], 'scheduled' );
		$this->schedule_next_event();
	}

	/* ============================================================
	 * Form handlers
	 * ============================================================ */

	/**
	 * Capability check for every handler (the nonce is checked right after).
	 */
	private function verify_capability() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'axolotl-safe-db-log-cleanup' ) );
		}
	}

	/**
	 * Back to the plugin screen.
	 *
	 * @param string $tab Tab.
	 * @param string $msg Message code.
	 */
	private function back( $tab, $msg ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::MENU_SLUG,
					'tab'        => $tab,
					'axsdlc_msg' => $msg,
				),
				admin_url( 'admin.php' )
			) . '#' . $tab
		);
		exit;
	}

	/**
	 * Manual run.
	 */
	public function handle_manual_cleanup_request() {
		$this->verify_capability();
		check_admin_referer( 'axsdlc_run', '_axsdlc_nonce' );

		$confirmed = isset( $_POST['axsdlc_confirmed_backup'] ) ? sanitize_text_field( wp_unslash( $_POST['axsdlc_confirmed_backup'] ) ) : '';
		$days      = isset( $_POST['axsdlc_retention'] ) ? $this->sanitize_retention_days( sanitize_text_field( wp_unslash( $_POST['axsdlc_retention'] ) ) ) : 30;

		if ( '1' !== $confirmed ) {
			$this->back( 'manual', 'backup_missing' );
		}

		$this->run_cleanup( $days, 'manual' );
		$this->back( 'manual', 'done' );
	}

	/**
	 * Schedule settings.
	 */
	public function handle_settings_request() {
		$this->verify_capability();
		check_admin_referer( 'axsdlc_save_settings', '_axsdlc_nonce' );

		$settings                      = $this->get_settings();
		$settings['retention_days']    = isset( $_POST['axsdlc_retention_auto'] ) ? $this->sanitize_retention_days( sanitize_text_field( wp_unslash( $_POST['axsdlc_retention_auto'] ) ) ) : 30;
		$settings['scheduler_enabled'] = isset( $_POST['axsdlc_scheduler_enabled'] ) ? 1 : 0;
		$settings['schedule_every']    = isset( $_POST['axsdlc_schedule_every'] ) ? $this->sanitize_schedule_every( sanitize_text_field( wp_unslash( $_POST['axsdlc_schedule_every'] ) ) ) : 1;
		$settings['schedule_time']     = isset( $_POST['axsdlc_schedule_time'] ) ? $this->sanitize_schedule_time( sanitize_text_field( wp_unslash( $_POST['axsdlc_schedule_time'] ) ) ) : '03:30';
		update_option( self::SETTINGS_KEY, $settings, false );

		$this->schedule_next_event();
		$this->back( 'automatic', 'settings_saved' );
	}

	/**
	 * Switches per entry and the "empty completely" option.
	 */
	public function handle_tables_request() {
		$this->verify_capability();
		check_admin_referer( 'axsdlc_save_tables', '_axsdlc_nonce' );

		$posted = isset( $_POST['axsdlc_tasks'] ) && is_array( $_POST['axsdlc_tasks'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['axsdlc_tasks'] ) ) : array();
		$tasks  = array();
		foreach ( $this->get_cleanup_plan( 30 ) as $task ) {
			$tasks[ $task['id'] ] = isset( $posted[ $task['id'] ] ) ? 1 : 0;
		}

		$settings                   = $this->get_settings();
		$settings['tasks']          = $tasks;
		$settings['allow_truncate'] = isset( $_POST['axsdlc_allow_truncate'] ) ? 1 : 0;
		update_option( self::SETTINGS_KEY, $settings, false );

		$this->back( 'tables', 'tables_saved' );
	}

	/**
	 * Preview: counts only, changes nothing. Result kept 10 minutes per user.
	 */
	public function handle_preview_request() {
		$this->verify_capability();
		check_admin_referer( 'axsdlc_preview', '_axsdlc_nonce' );

		$days = isset( $_POST['axsdlc_retention_preview'] ) ? $this->sanitize_retention_days( sanitize_text_field( wp_unslash( $_POST['axsdlc_retention_preview'] ) ) ) : $this->get_default_retention();
		set_transient( self::PREVIEW_KEY . get_current_user_id(), $this->preview_cleanup( $days ), 10 * MINUTE_IN_SECONDS );

		$this->back( 'preview', 'preview_done' );
	}

	/**
	 * Last log: manual run (transient) or scheduled run (option).
	 *
	 * @return array
	 */
	private function get_last_results() {
		$transient = get_transient( self::RESULTS_KEY );
		if ( is_array( $transient ) ) {
			return $transient;
		}
		$option = get_option( self::RESULTS_KEY, array() );
		return is_array( $option ) ? $option : array();
	}

	/* ============================================================
	 * Display texts
	 * ============================================================ */

	/**
	 * Status label.
	 *
	 * @param string $status Code.
	 * @return string
	 */
	public function status_label( $status ) {
		$labels = array(
			'ok'      => __( 'done', 'axolotl-safe-db-log-cleanup' ),
			'error'   => __( 'error', 'axolotl-safe-db-log-cleanup' ),
			'preview' => __( 'preview', 'axolotl-safe-db-log-cleanup' ),
			'display' => __( 'display only', 'axolotl-safe-db-log-cleanup' ),
			'off'     => __( 'off', 'axolotl-safe-db-log-cleanup' ),
			'skipped' => __( 'skipped', 'axolotl-safe-db-log-cleanup' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : (string) $status;
	}

	/**
	 * Badge class for a status.
	 *
	 * @param string $status Code.
	 * @return string
	 */
	private function status_badge_class( $status ) {
		switch ( $status ) {
			case 'ok':
				return 'axolotl-status--ok';
			case 'error':
				return 'axolotl-status--error';
			case 'preview':
			case 'display':
				return 'axolotl-status--preview';
			default:
				return 'axolotl-status--skipped';
		}
	}

	/**
	 * Detail text of a log row, translated now.
	 *
	 * @param array $row Log row.
	 * @return string
	 */
	public function detail_text( $row ) {
		$a = isset( $row['args'] ) ? array_values( (array) $row['args'] ) : array();
		$a = array_pad( $a, 4, '' );

		switch ( isset( $row['code'] ) ? $row['code'] : '' ) {
			case 'missing_table':
				return __( 'Table not found.', 'axolotl-safe-db-log-cleanup' );
			case 'owner_inactive':
				/* translators: %s: plugin name, e.g. "Rank Math" */
				return sprintf( __( 'Plugin "%s" is not active: the table is only shown, nothing is deleted.', 'axolotl-safe-db-log-cleanup' ), $a[0] );
			case 'disabled':
				return __( 'Switched off in the settings.', 'axolotl-safe-db-log-cleanup' );
			case 'truncate_off':
				return __( 'Table without a date column: only runs with the option "Empty tables without a date column completely".', 'axolotl-safe-db-log-cleanup' );
			case 'no_column':
				return __( 'No column defined.', 'axolotl-safe-db-log-cleanup' );
			case 'column_missing':
				/* translators: %s: column name */
				return sprintf( __( 'Column %s is missing (different plugin version?). Nothing deleted.', 'axolotl-safe-db-log-cleanup' ), $a[0] );
			case 'column_type':
				$expect = ( 'number' === $a[2] ) ? __( 'a number', 'axolotl-safe-db-log-cleanup' ) : __( 'a date', 'axolotl-safe-db-log-cleanup' );
				/* translators: 1: column name, 2: column type found, 3: "a number" or "a date" */
				return sprintf( __( 'Column %1$s has the type %2$s, expected was %3$s. Nothing deleted.', 'axolotl-safe-db-log-cleanup' ), $a[0], $a[1], $expect );
			case 'parent_missing':
				return __( 'Related table or column not found.', 'axolotl-safe-db-log-cleanup' );
			case 'preview_truncate':
				/* translators: 1: rows that would be deleted, 2: rows in the table */
				return sprintf( __( 'Would empty the table completely: %1$d of %2$d rows.', 'axolotl-safe-db-log-cleanup' ), (int) $a[0], (int) $a[1] );
			case 'preview_delete':
				/* translators: 1: column name, 2: rows that would be deleted, 3: rows in the table */
				return sprintf( __( 'Column %1$s: would delete %2$d of %3$d rows.', 'axolotl-safe-db-log-cleanup' ), $a[0], (int) $a[1], (int) $a[2] );
			case 'sql_error':
				/* translators: %s: database error message */
				return sprintf( __( 'Database error: %s', 'axolotl-safe-db-log-cleanup' ), $a[0] );
			case 'truncated':
				/* translators: %d: number of rows */
				return sprintf( __( 'Table emptied completely: %d rows.', 'axolotl-safe-db-log-cleanup' ), (int) $a[0] );
			case 'deleted':
				/* translators: 1: column name, 2: rows before, 3: rows deleted, 4: rows after */
				return sprintf( __( 'Column %1$s | before: %2$d, deleted: %3$d, after: %4$d', 'axolotl-safe-db-log-cleanup' ), $a[0], (int) $a[1], (int) $a[2], (int) $a[3] );
		}
		return isset( $row['details'] ) ? (string) $row['details'] : '';
	}

	/**
	 * Entry label, translated now when the entry is in the catalogue.
	 *
	 * @param array $row Log row.
	 * @return string
	 */
	private function row_label( $row ) {
		static $labels = null;
		if ( null === $labels ) {
			$labels = array();
			foreach ( $this->get_plan_catalog() as $task ) {
				$labels[ $task['id'] ] = $task['label'];
			}
		}
		if ( ! empty( $row['id'] ) && isset( $labels[ $row['id'] ] ) ) {
			return $labels[ $row['id'] ];
		}
		return isset( $row['label'] ) ? (string) $row['label'] : '';
	}

	/**
	 * Date and time in the site format.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private function format_time( $timestamp ) {
		if ( ! is_numeric( $timestamp ) ) {
			return (string) $timestamp;
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
	}

	/* ============================================================
	 * Rendering
	 * ============================================================ */

	/**
	 * Tabs. The premium add-on adds its own via "axsdlc_tabs" and renders
	 * them through "axsdlc_render_panel_{key}".
	 *
	 * @return array
	 */
	private function get_tabs() {
		return apply_filters(
			'axsdlc_tabs',
			array(
				'manual'    => array(
					'label' => __( 'Manual cleanup', 'axolotl-safe-db-log-cleanup' ),
					'icon'  => 'dashicons-database-remove',
				),
				'preview'   => array(
					'label' => __( 'Preview', 'axolotl-safe-db-log-cleanup' ),
					'icon'  => 'dashicons-visibility',
				),
				'tables'    => array(
					'label' => __( 'Tables', 'axolotl-safe-db-log-cleanup' ),
					'icon'  => 'dashicons-list-view',
				),
				'automatic' => array(
					'label' => __( 'Scheduled cleanup', 'axolotl-safe-db-log-cleanup' ),
					'icon'  => 'dashicons-clock',
				),
			)
		);
	}

	/**
	 * Retention options.
	 *
	 * @param int $selected Selected value.
	 */
	private function render_retention_options( $selected ) {
		foreach ( $this->retention_choices() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (int) $selected, (int) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
	}

	/**
	 * Success or error notice.
	 *
	 * @param string $type  success | error.
	 * @param string $title Bold part.
	 * @param string $text  Rest.
	 */
	private function notice( $type, $title, $text = '' ) {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p><strong>' . esc_html( $title ) . '</strong> ' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Log table (also used by the add-on).
	 *
	 * @param array $results Rows.
	 */
	public function render_results_table( $results ) {
		if ( empty( $results ) || ! is_array( $results ) ) {
			return;
		}
		?>
		<div class="axolotl-tablewrap">
			<table class="axolotl-status-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Table', 'axolotl-safe-db-log-cleanup' ); ?></th>
						<th><?php esc_html_e( 'Entry', 'axolotl-safe-db-log-cleanup' ); ?></th>
						<th><?php esc_html_e( 'Column', 'axolotl-safe-db-log-cleanup' ); ?></th>
						<th><?php esc_html_e( 'Rows', 'axolotl-safe-db-log-cleanup' ); ?></th>
						<th><?php esc_html_e( 'Status', 'axolotl-safe-db-log-cleanup' ); ?></th>
						<th><?php esc_html_e( 'Details', 'axolotl-safe-db-log-cleanup' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $results as $row ) : ?>
						<?php
						$rows  = isset( $row['rows'] ) ? $row['rows'] : null;
						$total = isset( $row['total'] ) ? $row['total'] : null;
						if ( null === $total ) {
							$cell = null === $rows ? '–' : number_format_i18n( (int) $rows );
						} else {
							/* translators: 1: affected rows, 2: rows in the table */
							$cell = sprintf( __( '%1$s of %2$s', 'axolotl-safe-db-log-cleanup' ), number_format_i18n( (int) $rows ), number_format_i18n( (int) $total ) );
						}
						?>
						<tr>
							<td><code class="axolotl-code"><?php echo esc_html( $row['table'] ); ?></code></td>
							<td><?php echo esc_html( $this->row_label( $row ) ); ?></td>
							<td>
								<?php if ( ! empty( $row['column'] ) ) : ?>
									<code class="axolotl-code"><?php echo esc_html( $row['column'] ); ?></code>
								<?php else : ?>
									&ndash;
								<?php endif; ?>
							</td>
							<td class="axsdlc-rows"><?php echo esc_html( $cell ); ?></td>
							<td><span class="axolotl-status <?php echo esc_attr( $this->status_badge_class( $row['status'] ) ); ?>"><?php echo esc_html( $this->status_label( $row['status'] ) ); ?></span></td>
							<td><?php echo esc_html( $this->detail_text( $row ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Tab "Manual cleanup".
	 *
	 * @param string $message Message code.
	 */
	private function render_manual_tab( $message ) {
		$data    = $this->get_last_results();
		$results = isset( $data['results'] ) && is_array( $data['results'] ) ? $data['results'] : array();

		if ( 'backup_missing' === $message ) {
			$this->notice( 'error', __( 'Cancelled:', 'axolotl-safe-db-log-cleanup' ), __( 'Please confirm a current, checked database backup before starting the cleanup.', 'axolotl-safe-db-log-cleanup' ) );
		}
		if ( 'done' === $message ) {
			$this->notice( 'success', __( 'Cleanup finished.', 'axolotl-safe-db-log-cleanup' ), __( 'The log of this run is shown below.', 'axolotl-safe-db-log-cleanup' ) );
		}
		?>
		<div class="axolotl-card">
			<h2 class="axolotl-card-title"><span class="dashicons dashicons-database-remove"></span> <?php esc_html_e( 'Manual cleanup', 'axolotl-safe-db-log-cleanup' ); ?></h2>
			<p class="axolotl-lead">
				<?php esc_html_e( 'Deletes entries older than the chosen retention in the tables switched on in the "Tables" tab. Tables of plugins that are not active are never touched. The "Preview" tab shows beforehand how many rows each table would lose.', 'axolotl-safe-db-log-cleanup' ); ?>
				<strong><?php esc_html_e( 'Only start when you have just checked that a current database backup exists and can be restored.', 'axolotl-safe-db-log-cleanup' ); ?></strong>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="axsdlc-run-form">
				<?php wp_nonce_field( 'axsdlc_run', '_axsdlc_nonce' ); ?>
				<input type="hidden" name="action" value="axsdlc_run">

				<div class="axolotl-field">
					<label for="axsdlc_retention"><?php esc_html_e( 'Retention', 'axolotl-safe-db-log-cleanup' ); ?></label>
					<select name="axsdlc_retention" id="axsdlc_retention">
						<?php $this->render_retention_options( $this->get_default_retention() ); ?>
					</select>
					<p class="axolotl-field-desc"><?php esc_html_e( 'Preselected is the default retention from the "Scheduled cleanup" tab. Applies to every switched-on entry with a date column.', 'axolotl-safe-db-log-cleanup' ); ?></p>
				</div>

				<div class="axolotl-field">
					<label class="axolotl-check">
						<input type="checkbox" name="axsdlc_confirmed_backup" value="1" required>
						<span><?php esc_html_e( 'I have just checked the database backup and confirm that a current backup exists.', 'axolotl-safe-db-log-cleanup' ); ?></span>
					</label>
				</div>

				<p class="axolotl-actions">
					<button type="submit" class="button button-primary button-large axolotl-btn-icon">
						<span class="dashicons dashicons-trash"></span> <?php esc_html_e( 'Start cleanup now', 'axolotl-safe-db-log-cleanup' ); ?>
					</button>
				</p>
			</form>
		</div>

		<?php do_action( 'axsdlc_manual_tab_after_form' ); ?>

		<?php if ( ! empty( $results ) ) : ?>
			<div class="axolotl-card">
				<h2 class="axolotl-card-title"><span class="dashicons dashicons-media-spreadsheet"></span> <?php esc_html_e( 'Last log', 'axolotl-safe-db-log-cleanup' ); ?></h2>
				<div class="axolotl-meta">
					<?php if ( ! empty( $data['ran_at'] ) ) : ?>
						<span class="axolotl-meta-item"><span class="axolotl-meta-key"><?php esc_html_e( 'Run at', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $this->format_time( $data['ran_at'] ) ); ?></strong></span>
					<?php endif; ?>
					<span class="axolotl-meta-item"><span class="axolotl-meta-key"><?php esc_html_e( 'Retention', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $this->retention_label( isset( $data['retention_days'] ) ? (int) $data['retention_days'] : 30 ) ); ?></strong></span>
					<?php if ( isset( $data['context'] ) && 'scheduled' === $data['context'] ) : ?>
						<span class="axolotl-meta-item"><span class="axolotl-badge axolotl-badge--auto"><?php esc_html_e( 'Scheduled run', 'axolotl-safe-db-log-cleanup' ); ?></span></span>
					<?php endif; ?>
				</div>
				<?php $this->render_results_table( $results ); ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Tab "Scheduled cleanup".
	 *
	 * @param string $message Message code.
	 */
	private function render_automatic_tab( $message ) {
		$settings = $this->get_settings();
		$next     = wp_next_scheduled( self::CRON_HOOK );

		if ( 'settings_saved' === $message ) {
			$this->notice( 'success', __( 'Settings saved.', 'axolotl-safe-db-log-cleanup' ), __( 'The schedule has been updated.', 'axolotl-safe-db-log-cleanup' ) );
		}
		?>
		<div class="axolotl-card">
			<h2 class="axolotl-card-title"><span class="dashicons dashicons-clock"></span> <?php esc_html_e( 'Scheduled cleanup', 'axolotl-safe-db-log-cleanup' ); ?></h2>
			<p class="axolotl-lead"><?php esc_html_e( 'Runs the same cleanup automatically, for example every day or every 7 days at a fixed time.', 'axolotl-safe-db-log-cleanup' ); ?></p>
			<p class="axolotl-hint"><?php esc_html_e( 'A good time is shortly after your regular database backup, so backup and cleanup run one after the other.', 'axolotl-safe-db-log-cleanup' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'axsdlc_save_settings', '_axsdlc_nonce' ); ?>
				<input type="hidden" name="action" value="axsdlc_save_settings">

				<div class="axolotl-field">
					<label class="axolotl-switch-wrap">
						<input type="checkbox" name="axsdlc_scheduler_enabled" value="1" <?php checked( $settings['scheduler_enabled'], 1 ); ?> hidden>
						<span class="axolotl-switch<?php echo esc_attr( $settings['scheduler_enabled'] ? ' is-on' : '' ); ?>"><span class="axolotl-switch-knob"></span></span>
						<span><?php esc_html_e( 'Run the cleanup automatically', 'axolotl-safe-db-log-cleanup' ); ?></span>
					</label>
				</div>

				<div class="axolotl-field">
					<label for="axsdlc_retention_auto"><?php esc_html_e( 'Default retention', 'axolotl-safe-db-log-cleanup' ); ?></label>
					<select name="axsdlc_retention_auto" id="axsdlc_retention_auto">
						<?php $this->render_retention_options( $settings['retention_days'] ); ?>
					</select>
					<p class="axolotl-field-desc"><?php esc_html_e( 'Used by the scheduled run and preselected for the manual cleanup and the preview. Which entries run is set in the "Tables" tab.', 'axolotl-safe-db-log-cleanup' ); ?></p>
				</div>

				<div class="axolotl-grid-2">
					<div class="axolotl-field">
						<label for="axsdlc_schedule_every"><?php esc_html_e( 'Interval (days)', 'axolotl-safe-db-log-cleanup' ); ?></label>
						<input type="number" min="1" max="30" name="axsdlc_schedule_every" id="axsdlc_schedule_every" value="<?php echo esc_attr( $settings['schedule_every'] ); ?>" class="small-text">
						<p class="axolotl-field-desc"><?php esc_html_e( '1 = daily, 7 = every 7 days.', 'axolotl-safe-db-log-cleanup' ); ?></p>
					</div>
					<div class="axolotl-field">
						<label for="axsdlc_schedule_time"><?php esc_html_e( 'Time', 'axolotl-safe-db-log-cleanup' ); ?></label>
						<input type="time" name="axsdlc_schedule_time" id="axsdlc_schedule_time" value="<?php echo esc_attr( $settings['schedule_time'] ); ?>">
						<p class="axolotl-field-desc"><?php esc_html_e( 'In the time zone of this site.', 'axolotl-safe-db-log-cleanup' ); ?></p>
					</div>
				</div>

				<p class="axolotl-actions">
					<button type="submit" class="button button-primary button-large axolotl-btn-icon">
						<span class="dashicons dashicons-saved"></span> <?php esc_html_e( 'Save schedule', 'axolotl-safe-db-log-cleanup' ); ?>
					</button>
				</p>
			</form>
		</div>

		<div class="axolotl-card axolotl-card--muted">
			<h2 class="axolotl-card-title"><span class="dashicons dashicons-info-outline"></span> <?php esc_html_e( 'Status', 'axolotl-safe-db-log-cleanup' ); ?></h2>
			<div class="axolotl-detail-grid">
				<div class="axolotl-detail-item"><span><?php esc_html_e( 'Schedule', 'axolotl-safe-db-log-cleanup' ); ?></span>
					<strong>
						<?php if ( $settings['scheduler_enabled'] ) : ?>
							<span class="axolotl-status axolotl-status--ok"><?php esc_html_e( 'active', 'axolotl-safe-db-log-cleanup' ); ?></span>
						<?php else : ?>
							<span class="axolotl-status axolotl-status--skipped"><?php esc_html_e( 'inactive', 'axolotl-safe-db-log-cleanup' ); ?></span>
						<?php endif; ?>
					</strong>
				</div>
				<div class="axolotl-detail-item"><span><?php esc_html_e( 'Default retention', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $this->retention_label( $settings['retention_days'] ) ); ?></strong></div>
				<div class="axolotl-detail-item"><span><?php esc_html_e( 'Interval', 'axolotl-safe-db-log-cleanup' ); ?></span><strong>
					<?php
					/* translators: %d: number of days */
					echo esc_html( sprintf( _n( 'every %d day', 'every %d days', $settings['schedule_every'], 'axolotl-safe-db-log-cleanup' ), $settings['schedule_every'] ) );
					?>
				</strong></div>
				<div class="axolotl-detail-item"><span><?php esc_html_e( 'Time', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $settings['schedule_time'] ); ?></strong></div>
				<div class="axolotl-detail-item"><span><?php esc_html_e( 'Next run', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $next ? $this->format_time( $next ) : __( 'none scheduled', 'axolotl-safe-db-log-cleanup' ) ); ?></strong></div>
			</div>
		</div>

		<?php
		do_action( 'axsdlc_automatic_tab_after' );
	}

	/**
	 * Tab "Preview": dry run, read only.
	 *
	 * @param string $message Message code.
	 */
	private function render_preview_tab( $message ) {
		$data     = get_transient( self::PREVIEW_KEY . get_current_user_id() );
		$data     = is_array( $data ) ? $data : array();
		$results  = isset( $data['results'] ) && is_array( $data['results'] ) ? $data['results'] : array();
		$selected = isset( $data['retention_days'] ) ? (int) $data['retention_days'] : $this->get_default_retention();

		$total    = 0;
		$affected = 0;
		foreach ( $results as $row ) {
			if ( 'preview' === $row['status'] && (int) $row['rows'] > 0 ) {
				++$affected;
				$total += (int) $row['rows'];
			}
		}
		?>
		<div class="axolotl-card">
			<h2 class="axolotl-card-title"><span class="dashicons dashicons-visibility"></span> <?php esc_html_e( 'Preview', 'axolotl-safe-db-log-cleanup' ); ?></h2>
			<p class="axolotl-lead"><?php esc_html_e( 'Counts with exactly the same conditions as the real run and shows for each table the column used and how many rows would be deleted. Nothing is changed.', 'axolotl-safe-db-log-cleanup' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'axsdlc_preview', '_axsdlc_nonce' ); ?>
				<input type="hidden" name="action" value="axsdlc_preview">
				<div class="axolotl-field">
					<label for="axsdlc_retention_preview"><?php esc_html_e( 'Retention for the preview', 'axolotl-safe-db-log-cleanup' ); ?></label>
					<select name="axsdlc_retention_preview" id="axsdlc_retention_preview">
						<?php $this->render_retention_options( $selected ); ?>
					</select>
				</div>
				<p class="axolotl-actions">
					<button type="submit" class="button button-primary button-large axolotl-btn-icon">
						<span class="dashicons dashicons-visibility"></span> <?php esc_html_e( 'Calculate preview', 'axolotl-safe-db-log-cleanup' ); ?>
					</button>
				</p>
			</form>
		</div>

		<?php if ( ! empty( $results ) ) : ?>
			<div class="axolotl-card">
				<h2 class="axolotl-card-title"><span class="dashicons dashicons-media-spreadsheet"></span> <?php esc_html_e( 'Preview result', 'axolotl-safe-db-log-cleanup' ); ?></h2>
				<div class="axolotl-meta">
					<span class="axolotl-meta-item"><span class="axolotl-meta-key"><?php esc_html_e( 'Calculated at', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $this->format_time( isset( $data['ran_at'] ) ? $data['ran_at'] : '' ) ); ?></strong></span>
					<span class="axolotl-meta-item"><span class="axolotl-meta-key"><?php esc_html_e( 'Retention', 'axolotl-safe-db-log-cleanup' ); ?></span><strong><?php echo esc_html( $this->retention_label( $selected ) ); ?></strong></span>
					<span class="axolotl-meta-item"><span class="axolotl-meta-key"><?php esc_html_e( 'Would delete', 'axolotl-safe-db-log-cleanup' ); ?></span><strong>
						<?php
						/* translators: 1: number of rows, 2: number of tables */
						echo esc_html( sprintf( __( '%1$s rows in %2$s tables', 'axolotl-safe-db-log-cleanup' ), number_format_i18n( $total ), number_format_i18n( $affected ) ) );
						?>
					</strong></span>
				</div>
				<?php $this->render_results_table( $results ); ?>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * Tab "Tables": every entry on/off, column and state visible.
	 *
	 * @param string $message Message code.
	 */
	private function render_tables_tab( $message ) {
		$settings = $this->get_settings();
		$plan     = $this->get_cleanup_plan( $settings['retention_days'] );

		if ( 'tables_saved' === $message ) {
			$this->notice( 'success', __( 'Selection saved.', 'axolotl-safe-db-log-cleanup' ), __( 'It applies to the manual and the scheduled cleanup.', 'axolotl-safe-db-log-cleanup' ) );
		}
		?>
		<div class="axolotl-card">
			<h2 class="axolotl-card-title"><span class="dashicons dashicons-list-view"></span> <?php esc_html_e( 'What gets cleaned', 'axolotl-safe-db-log-cleanup' ); ?></h2>
			<p class="axolotl-lead"><?php esc_html_e( 'Every entry can be switched on and off. Entries with a column are cleaned by that one fixed column; if it is missing or has a different type, nothing is deleted. Entries marked "empty completely" have no date column and only run with the switch below. Tables of plugins that are not active are only shown.', 'axolotl-safe-db-log-cleanup' ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'axsdlc_save_tables', '_axsdlc_nonce' ); ?>
				<input type="hidden" name="action" value="axsdlc_save_tables">

				<div class="axolotl-callout axolotl-callout--warn">
					<label class="axolotl-switch-wrap">
						<input type="checkbox" name="axsdlc_allow_truncate" value="1" <?php checked( $settings['allow_truncate'], 1 ); ?> hidden>
						<span class="axolotl-switch<?php echo esc_attr( $settings['allow_truncate'] ? ' is-on' : '' ); ?>"><span class="axolotl-switch-knob"></span></span>
						<span><?php esc_html_e( 'Empty tables without a date column completely', 'axolotl-safe-db-log-cleanup' ); ?></span>
					</label>
					<p class="axolotl-field-desc"><?php esc_html_e( 'These tables have no column that tells the age of an entry. They only run when this switch and the entry itself are on, and are then emptied completely, regardless of the retention.', 'axolotl-safe-db-log-cleanup' ); ?></p>
				</div>

				<div class="axolotl-tablewrap">
					<table class="axolotl-status-table">
						<thead>
							<tr>
								<th><?php esc_html_e( 'On', 'axolotl-safe-db-log-cleanup' ); ?></th>
								<th><?php esc_html_e( 'Entry', 'axolotl-safe-db-log-cleanup' ); ?></th>
								<th><?php esc_html_e( 'Table', 'axolotl-safe-db-log-cleanup' ); ?></th>
								<th><?php esc_html_e( 'Column', 'axolotl-safe-db-log-cleanup' ); ?></th>
								<th><?php esc_html_e( 'State', 'axolotl-safe-db-log-cleanup' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $plan as $task ) :
								$on = $this->task_enabled( $task, $settings );
								if ( ! $this->table_exists( $task['table'] ) ) {
									$state = __( 'table not found', 'axolotl-safe-db-log-cleanup' );
									$cls   = 'axolotl-status--skipped';
								} elseif ( ! $this->owner_active( isset( $task['owner'] ) ? $task['owner'] : array() ) ) {
									/* translators: %s: plugin name */
									$state = sprintf( __( '%s not active: display only', 'axolotl-safe-db-log-cleanup' ), isset( $task['owner']['name'] ) ? $task['owner']['name'] : '' );
									$cls   = 'axolotl-status--preview';
								} else {
									$state = __( 'present', 'axolotl-safe-db-log-cleanup' );
									$cls   = 'axolotl-status--ok';
								}
								?>
								<tr>
									<td>
										<label class="axolotl-switch-wrap">
											<input type="checkbox" name="axsdlc_tasks[<?php echo esc_attr( $task['id'] ); ?>]" value="1" <?php checked( $on ); ?> hidden>
											<span class="axolotl-switch<?php echo esc_attr( $on ? ' is-on' : '' ); ?>"><span class="axolotl-switch-knob"></span></span>
										</label>
									</td>
									<td>
										<?php echo esc_html( $task['label'] ); ?>
										<?php if ( ! empty( $task['note'] ) ) : ?>
											<br><span class="axolotl-field-desc"><?php echo esc_html( $task['note'] ); ?></span>
										<?php endif; ?>
									</td>
									<td><code class="axolotl-code"><?php echo esc_html( $task['table'] ); ?></code></td>
									<td>
										<?php if ( 'truncate' === $task['type'] ) : ?>
											<span class="axolotl-status axolotl-status--error"><?php esc_html_e( 'empty completely', 'axolotl-safe-db-log-cleanup' ); ?></span>
										<?php else : ?>
											<code class="axolotl-code"><?php echo esc_html( $task['column'] ); ?></code>
										<?php endif; ?>
									</td>
									<td><span class="axolotl-status <?php echo esc_attr( $cls ); ?>"><?php echo esc_html( $state ); ?></span></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<p class="axolotl-actions">
					<button type="submit" class="button button-primary button-large axolotl-btn-icon">
						<span class="dashicons dashicons-saved"></span> <?php esc_html_e( 'Save selection', 'axolotl-safe-db-log-cleanup' ); ?>
					</button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * The admin screen.
	 */
	public function render_admin_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$tabs       = $this->get_tabs();
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'manual'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects the visible tab.
		$message    = isset( $_GET['axsdlc_msg'] ) ? sanitize_key( wp_unslash( $_GET['axsdlc_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only selects a fixed notice text.
		if ( ! isset( $tabs[ $active_tab ] ) ) {
			$active_tab = 'manual';
		}
		?>
		<div class="wrap axolotl-wrap axsdlc-wrap">
			<div class="axolotl-header">
				<div class="axolotl-brand">
					<?php if ( file_exists( AXSDLC_DIR . 'assets/axolotl.png' ) ) : ?>
						<img class="axolotl-logo-img" src="<?php echo esc_url( AXSDLC_URL . 'assets/axolotl.png' ); ?>" alt="" aria-hidden="true" />
					<?php else : ?>
						<span class="axolotl-logo" aria-hidden="true"><span class="dashicons dashicons-database"></span></span>
					<?php endif; ?>
					<div class="axolotl-brand-text">
						<h1><?php esc_html_e( 'Safe DB Log Cleanup', 'axolotl-safe-db-log-cleanup' ); ?></h1>
						<p>
							<?php
							/* translators: %s: plugin version number */
							printf( esc_html__( 'by medienvirus · Version %s', 'axolotl-safe-db-log-cleanup' ), esc_html( AXSDLC_VERSION ) );
							?>
						</p>
					</div>
					<div class="axolotl-brand-badges">
						<?php do_action( 'axsdlc_header_badges' ); ?>
						<span class="axolotl-brand-suite">AXOLOTL SUITE</span>
					</div>
				</div>
			</div>
			<hr class="wp-header-end" />

			<nav class="axolotl-tabs" role="tablist">
				<?php foreach ( $tabs as $key => $tab ) : ?>
					<button type="button" class="axolotl-tab<?php echo esc_attr( $key === $active_tab ? ' is-active' : '' ); ?>" data-axolotl-tab="<?php echo esc_attr( $key ); ?>" role="tab" aria-selected="<?php echo esc_attr( $key === $active_tab ? 'true' : 'false' ); ?>">
						<span class="dashicons <?php echo esc_attr( isset( $tab['icon'] ) ? $tab['icon'] : 'dashicons-admin-generic' ); ?>"></span> <?php echo esc_html( $tab['label'] ); ?>
					</button>
				<?php endforeach; ?>
			</nav>

			<?php foreach ( $tabs as $key => $tab ) : ?>
				<div class="axolotl-tabpanel" data-axolotl-panel="<?php echo esc_attr( $key ); ?>"<?php if ( $key !== $active_tab ) : ?> hidden<?php endif; ?>>
					<?php
					if ( 'manual' === $key ) {
						$this->render_manual_tab( $message );
					} elseif ( 'automatic' === $key ) {
						$this->render_automatic_tab( $message );
					} elseif ( 'preview' === $key ) {
						$this->render_preview_tab( $message );
					} elseif ( 'tables' === $key ) {
						$this->render_tables_tab( $message );
					} else {
						do_action( 'axsdlc_render_panel_' . $key, $message );
					}
					?>
				</div>
			<?php endforeach; ?>

			<?php if ( ! defined( 'AXSDLCP_VERSION' ) ) : ?>
				<div class="axolotl-card axolotl-card--muted axsdlc-premium-note">
					<h2 class="axolotl-card-title"><span class="dashicons dashicons-backup"></span> <?php esc_html_e( 'Premium add-on', 'axolotl-safe-db-log-cleanup' ); ?></h2>
					<p><?php esc_html_e( 'Optional and separate: a backup of every deleted row with one-click restore, and your own retention values such as 60, 90 or 365 days. Everything on this page works without it.', 'axolotl-safe-db-log-cleanup' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( axsdlc_premium_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more about Premium', 'axolotl-safe-db-log-cleanup' ); ?></a></p>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
