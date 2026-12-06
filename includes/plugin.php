<?php
/**
 * WordPress wiring for Lostcopse.
 *
 * @package Lostcopse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Table names.
 *
 * @return array{logs:string, redirects:string}
 */
function lostcopse_tables() {
	global $wpdb;
	return array(
		'logs'      => $wpdb->prefix . 'lostcopse_logs',
		'redirects' => $wpdb->prefix . 'lostcopse_redirects',
	);
}

/**
 * Default options.
 *
 * @return array
 */
function lostcopse_default_options() {
	return array(
		'ignore_admins' => 1,
		'retention_days' => 30,
		'skip_favicon'  => 1,
	);
}

function lostcopse_get_options() {
	$stored = get_option( 'lostcopse_options', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	return array_merge( lostcopse_default_options(), $stored );
}

/**
 * SQL for the logs table (utf8mb4-safe unique key).
 *
 * @return string
 */
function lostcopse_logs_schema() {
	global $wpdb;
	$tables  = lostcopse_tables();
	$charset = $wpdb->get_charset_collate();
	return "CREATE TABLE {$tables['logs']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		path varchar(191) NOT NULL,
		query_string varchar(191) NOT NULL DEFAULT '',
		path_query_hash char(32) NOT NULL,
		referrer varchar(255) NOT NULL DEFAULT '',
		hit_count bigint(20) unsigned NOT NULL DEFAULT 1,
		first_seen datetime NOT NULL,
		last_seen datetime NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY path_query_hash (path_query_hash),
		KEY last_seen (last_seen),
		KEY hit_count (hit_count)
	) {$charset};";
}

/**
 * Prepare an existing logs table before dbDelta adds the hash unique key.
 *
 * Drops the old composite unique index (path, query_string), which can
 * exceed the 767-byte InnoDB limit under utf8mb4, and backfills hashes.
 */
function lostcopse_prepare_logs_table() {
	global $wpdb;
	$table  = lostcopse_tables()['logs'];
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( $table !== $exists ) {
		return;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Activation migration.
	$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 );
	if ( ! is_array( $columns ) ) {
		$columns = array();
	}
	if ( ! in_array( 'path_query_hash', $columns, true ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Activation migration.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD path_query_hash char(32) NOT NULL DEFAULT %s', $table, '' ) );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation backfill.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT id, path, query_string FROM %i WHERE path_query_hash = %s OR path_query_hash IS NULL',
			$table,
			''
		)
	);
	if ( $rows ) {
		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Activation backfill.
			$wpdb->update(
				$table,
				array( 'path_query_hash' => lostcopse_path_query_hash( $row->path, $row->query_string ) ),
				array( 'id' => (int) $row->id ),
				array( '%s' ),
				array( '%d' )
			);
		}
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Index inspection.
	$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ) );
	$has_old = false;
	if ( $indexes ) {
		foreach ( $indexes as $index ) {
			if ( isset( $index->Key_name ) && 'path_query' === $index->Key_name ) {
				$has_old = true;
				break;
			}
		}
	}
	if ( $has_old ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drop oversized composite index.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX path_query', $table ) );
	}
}

/**
 * Create tables and schedule cleanup.
 */
function lostcopse_activate() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$tables  = lostcopse_tables();
	$charset = $wpdb->get_charset_collate();
	lostcopse_prepare_logs_table();
	dbDelta( lostcopse_logs_schema() );
	$redirects = "CREATE TABLE {$tables['redirects']} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		source_path varchar(191) NOT NULL,
		target varchar(255) NOT NULL,
		status_code smallint(3) unsigned NOT NULL DEFAULT 301,
		enabled tinyint(1) NOT NULL DEFAULT 1,
		hit_count bigint(20) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		UNIQUE KEY source_path (source_path)
	) {$charset};";
	dbDelta( $redirects );
	if ( false === get_option( 'lostcopse_options', false ) ) {
		add_option( 'lostcopse_options', lostcopse_default_options() );
	}
	if ( ! wp_next_scheduled( 'lostcopse_cleanup' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'lostcopse_cleanup' );
	}
}

function lostcopse_deactivate() {
	$timestamp = wp_next_scheduled( 'lostcopse_cleanup' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'lostcopse_cleanup' );
	}
}

add_action( 'template_redirect', 'lostcopse_maybe_redirect', 1 );
add_action( 'template_redirect', 'lostcopse_maybe_log', 20 );
add_action( 'admin_menu', 'lostcopse_menu' );
add_action( 'admin_init', 'lostcopse_handle_actions' );
add_action( 'lostcopse_cleanup', 'lostcopse_run_cleanup' );

/**
 * Apply a stored redirect.
 */
function lostcopse_maybe_redirect() {
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
		return;
	}
	$parsed = lostcopse_parse_uri( lostcopse_request_uri() );
	global $wpdb;
	$redirects = $wpdb->prefix . 'lostcopse_redirects';
	$cache_key = 'redirect_' . md5( $parsed['path'] );
	$row       = wp_cache_get( $cache_key, 'lostcopse' );
	if ( false === $row ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no core API.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE source_path = %s AND enabled = 1 LIMIT 1',
				$redirects,
				$parsed['path']
			)
		);
		wp_cache_set( $cache_key, $row, 'lostcopse' );
	}
	if ( ! $row ) {
		return;
	}
	$target = lostcopse_sanitize_target( $row->target, home_url() );
	if ( ! $target ) {
		return;
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table increment.
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hit_count = hit_count + 1 WHERE id = %d', $redirects, $row->id ) );
	wp_cache_delete( $cache_key, 'lostcopse' );
	$code = ( 302 === (int) $row->status_code ) ? 302 : 301;
	wp_safe_redirect( $target, $code );
	exit;
}

/**
 * Log a 404.
 */
function lostcopse_maybe_log() {
	if ( ! is_404() ) {
		return;
	}
	if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
		return;
	}
	$options = lostcopse_get_options();
	if ( ! empty( $options['ignore_admins'] ) && is_user_logged_in() && current_user_can( 'manage_options' ) ) {
		return;
	}
	$parsed = lostcopse_parse_uri( lostcopse_request_uri() );
	if ( ! empty( $options['skip_favicon'] ) && '/favicon.ico' === $parsed['path'] ) {
		return;
	}
	$referrer = '';
	if ( ! empty( $_SERVER['HTTP_REFERER'] ) ) {
		$referrer = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
		if ( strlen( $referrer ) > 255 ) {
			$referrer = substr( $referrer, 0, 255 );
		}
	}
	global $wpdb;
	$logs = $wpdb->prefix . 'lostcopse_logs';
	$now  = current_time( 'mysql' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no core API.
	$hash = lostcopse_path_query_hash( $parsed['path'], $parsed['query'] );
	$existing = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT id FROM %i WHERE path_query_hash = %s LIMIT 1',
			$logs,
			$hash
		)
	);
	if ( $existing ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table increment.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET hit_count = hit_count + 1, last_seen = %s, referrer = %s WHERE id = %d',
				$logs,
				$now,
				$referrer,
				(int) $existing
			)
		);
	} else {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table insert.
		$wpdb->insert(
			$logs,
			array(
				'path'            => $parsed['path'],
				'query_string'    => $parsed['query'],
				'path_query_hash' => $hash,
				'referrer'        => $referrer,
				'hit_count'       => 1,
				'first_seen'      => $now,
				'last_seen'       => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);
	}
}

function lostcopse_run_cleanup() {
	$options = lostcopse_get_options();
	$days    = (int) $options['retention_days'];
	if ( $days < 1 ) {
		return;
	}
	global $wpdb;
	$logs   = $wpdb->prefix . 'lostcopse_logs';
	$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table retention cleanup.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE last_seen < %s', $logs, $cutoff ) );
}

function lostcopse_menu() {
	add_management_page(
		__( 'Lostcopse', 'lostcopse' ),
		__( 'Lostcopse', 'lostcopse' ),
		'manage_options',
		'lostcopse',
		'lostcopse_render'
	);
}

function lostcopse_handle_actions() {
	if ( ! is_admin() || empty( $_REQUEST['page'] ) || 'lostcopse' !== sanitize_key( wp_unslash( $_REQUEST['page'] ) ) ) {
		return;
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! empty( $_POST['lostcopse_save_options'] ) && check_admin_referer( 'lostcopse_options' ) ) {
		$options = lostcopse_get_options();
		$options['ignore_admins']  = empty( $_POST['ignore_admins'] ) ? 0 : 1;
		$options['skip_favicon']   = empty( $_POST['skip_favicon'] ) ? 0 : 1;
		$options['retention_days'] = isset( $_POST['retention_days'] ) ? max( 0, (int) $_POST['retention_days'] ) : 30;
		update_option( 'lostcopse_options', $options );
		add_settings_error( 'lostcopse', 'saved', __( 'Settings saved.', 'lostcopse' ), 'updated' );
	}
	if ( ! empty( $_POST['lostcopse_add_redirect'] ) && check_admin_referer( 'lostcopse_add_redirect' ) ) {
		$source_raw = isset( $_POST['source_path'] ) ? sanitize_text_field( wp_unslash( $_POST['source_path'] ) ) : '';
		$target_raw = isset( $_POST['target'] ) ? sanitize_text_field( wp_unslash( $_POST['target'] ) ) : '';
		$source     = lostcopse_parse_uri( $source_raw );
		$target     = lostcopse_sanitize_target( $target_raw, home_url() );
		$code   = ( isset( $_POST['status_code'] ) && '302' === $_POST['status_code'] ) ? 302 : 301;
		if ( $target && '/' !== $source['path'] ) {
			global $wpdb;
			$redirects = $wpdb->prefix . 'lostcopse_redirects';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table upsert.
			$wpdb->replace(
				$redirects,
				array(
					'source_path' => $source['path'],
					'target'      => $target,
					'status_code' => $code,
					'enabled'     => 1,
					'hit_count'   => 0,
				),
				array( '%s', '%s', '%d', '%d', '%d' )
			);
			wp_cache_delete( 'redirect_' . md5( $source['path'] ), 'lostcopse' );
			add_settings_error( 'lostcopse', 'redirect', __( 'Redirect saved.', 'lostcopse' ), 'updated' );
		} else {
			add_settings_error( 'lostcopse', 'redirect', __( 'The target must be a path starting with / or a URL on this site. The source cannot be the homepage.', 'lostcopse' ), 'error' );
		}
	}
	if ( ! empty( $_GET['lostcopse_delete_log'] ) && check_admin_referer( 'lostcopse_delete_log' ) ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
		$wpdb->delete( $wpdb->prefix . 'lostcopse_logs', array( 'id' => absint( $_GET['lostcopse_delete_log'] ) ), array( '%d' ) );
		add_settings_error( 'lostcopse', 'deleted', __( 'Log row deleted.', 'lostcopse' ), 'updated' );
	}
	if ( ! empty( $_GET['lostcopse_delete_redirect'] ) && check_admin_referer( 'lostcopse_delete_redirect' ) ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
		$wpdb->delete( $wpdb->prefix . 'lostcopse_redirects', array( 'id' => absint( $_GET['lostcopse_delete_redirect'] ) ), array( '%d' ) );
		add_settings_error( 'lostcopse', 'deleted', __( 'Redirect deleted.', 'lostcopse' ), 'updated' );
	}
	if ( ! empty( $_GET['lostcopse_export'] ) && check_admin_referer( 'lostcopse_export' ) ) {
		lostcopse_export_csv();
	}
}

function lostcopse_export_csv() {
	global $wpdb;
	$logs = $wpdb->prefix . 'lostcopse_logs';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; no core API.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT path, query_string, referrer, hit_count, first_seen, last_seen FROM %i ORDER BY hit_count DESC, last_seen DESC',
			$logs
		),
		ARRAY_A
	);
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=lostcopse.csv' );
	$csv = lostcopse_csv_row( array( 'path', 'query', 'referrer', 'hits', 'first_seen', 'last_seen' ) ) . "\r\n";
	foreach ( $rows as $row ) {
		$csv .= lostcopse_csv_row(
			array(
				$row['path'],
				$row['query_string'],
				$row['referrer'],
				$row['hit_count'],
				$row['first_seen'],
				$row['last_seen'],
			)
		) . "\r\n";
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download; fields are quoted by lostcopse_csv_row().
	echo $csv;
	exit;
}

function lostcopse_render() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	settings_errors( 'lostcopse' );
	global $wpdb;
	$options = lostcopse_get_options();
	$logs_table  = $wpdb->prefix . 'lostcopse_logs';
	$redir_table = $wpdb->prefix . 'lostcopse_redirects';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table admin list.
	$logs = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT * FROM %i ORDER BY hit_count DESC, last_seen DESC LIMIT 200',
			$logs_table
		)
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table admin list.
	$redirs = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT * FROM %i ORDER BY source_path ASC',
			$redir_table
		)
	);
	$export  = wp_nonce_url( admin_url( 'tools.php?page=lostcopse&lostcopse_export=1' ), 'lostcopse_export' );
	?>
	<div class="wrap">
		<h1><?php echo esc_html__( 'Lostcopse', 'lostcopse' ); ?></h1>
		<p><?php echo esc_html__( 'A lightweight log of 404 paths with simple 301/302 redirects. IP addresses are not stored. Nothing is sent off-site.', 'lostcopse' ); ?></p>
		<p><a class="button" href="<?php echo esc_url( $export ); ?>"><?php echo esc_html__( 'Export CSV', 'lostcopse' ); ?></a></p>

		<h2><?php echo esc_html__( 'Recent 404 paths', 'lostcopse' ); ?></h2>
		<table class="widefat striped">
			<thead><tr><th><?php echo esc_html__( 'Path', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Hits', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Last referrer', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Last seen', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Actions', 'lostcopse' ); ?></th></tr></thead>
			<tbody>
			<?php if ( ! $logs ) : ?>
				<tr><td colspan="5"><?php echo esc_html__( 'No 404s have been recorded yet.', 'lostcopse' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $logs as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( $row->path . ( $row->query_string ? '?' . $row->query_string : '' ) ); ?></code></td>
					<td><?php echo (int) $row->hit_count; ?></td>
					<td><?php echo $row->referrer ? esc_html( $row->referrer ) : '&mdash;'; ?></td>
					<td><?php echo esc_html( $row->last_seen ); ?></td>
					<td>
						<?php
						$del = wp_nonce_url( admin_url( 'tools.php?page=lostcopse&lostcopse_delete_log=' . (int) $row->id ), 'lostcopse_delete_log' );
						?>
						<a href="<?php echo esc_url( $del ); ?>"><?php echo esc_html__( 'Delete', 'lostcopse' ); ?></a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php echo esc_html__( 'Add a redirect', 'lostcopse' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'lostcopse_add_redirect' ); ?>
			<p>
				<label><?php echo esc_html__( 'Source path', 'lostcopse' ); ?> <input type="text" name="source_path" class="regular-text" placeholder="/old-page" required /></label>
				<label><?php echo esc_html__( 'Target', 'lostcopse' ); ?> <input type="text" name="target" class="regular-text" placeholder="/new-page" required /></label>
				<label><?php echo esc_html__( 'Status', 'lostcopse' ); ?>
					<select name="status_code">
						<option value="301">301</option>
						<option value="302">302</option>
					</select>
				</label>
				<button type="submit" class="button button-primary" name="lostcopse_add_redirect" value="1"><?php echo esc_html__( 'Save redirect', 'lostcopse' ); ?></button>
			</p>
			<p class="description"><?php echo esc_html__( 'Target must start with / or be a URL on this site. Open redirects are rejected.', 'lostcopse' ); ?></p>
		</form>

		<h2><?php echo esc_html__( 'Redirects', 'lostcopse' ); ?></h2>
		<table class="widefat striped">
			<thead><tr><th><?php echo esc_html__( 'Source', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Target', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Status', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Hits', 'lostcopse' ); ?></th><th><?php echo esc_html__( 'Actions', 'lostcopse' ); ?></th></tr></thead>
			<tbody>
			<?php if ( ! $redirs ) : ?>
				<tr><td colspan="5"><?php echo esc_html__( 'No redirects yet.', 'lostcopse' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $redirs as $row ) : ?>
				<tr>
					<td><code><?php echo esc_html( $row->source_path ); ?></code></td>
					<td><code><?php echo esc_html( $row->target ); ?></code></td>
					<td><?php echo (int) $row->status_code; ?></td>
					<td><?php echo (int) $row->hit_count; ?></td>
					<td>
						<?php $del = wp_nonce_url( admin_url( 'tools.php?page=lostcopse&lostcopse_delete_redirect=' . (int) $row->id ), 'lostcopse_delete_redirect' ); ?>
						<a href="<?php echo esc_url( $del ); ?>"><?php echo esc_html__( 'Delete', 'lostcopse' ); ?></a>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h2><?php echo esc_html__( 'Settings', 'lostcopse' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'lostcopse_options' ); ?>
			<p><label><input type="checkbox" name="ignore_admins" value="1" <?php checked( ! empty( $options['ignore_admins'] ) ); ?> /> <?php echo esc_html__( 'Do not log 404s for administrators who are logged in', 'lostcopse' ); ?></label></p>
			<p><label><input type="checkbox" name="skip_favicon" value="1" <?php checked( ! empty( $options['skip_favicon'] ) ); ?> /> <?php echo esc_html__( 'Ignore /favicon.ico', 'lostcopse' ); ?></label></p>
			<p><label><?php echo esc_html__( 'Delete log rows after how many days? (0 keeps them)', 'lostcopse' ); ?>
				<input type="number" name="retention_days" min="0" step="1" value="<?php echo esc_attr( (int) $options['retention_days'] ); ?>" class="small-text" />
			</label></p>
			<p><button type="submit" class="button" name="lostcopse_save_options" value="1"><?php echo esc_html__( 'Save settings', 'lostcopse' ); ?></button></p>
		</form>
		<p>
			<?php
			echo wp_kses_post(
				sprintf(
					/* translators: %s: URL to the optional Pro add-on on Gumroad. */
					__( 'Optional Pro extras (suggested targets, regex redirects, and an opt-in weekly email digest) will be sold separately on <a href="%s">Gumroad</a>. They are not bundled as locked features here.', 'lostcopse' ),
					esc_url( 'https://woodbetweenstudio.gumroad.com/l/lostcopse-pro' )
				)
			);
			?>
		</p>
	</div>
	<?php
}
