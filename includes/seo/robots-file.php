<?php
/**
 * The robots.txt file in the site's folder (0.7.0).
 *
 * WordPress answers `/robots.txt` only when the web server hands the request
 * to it. Some hosts answer it first with a generic file of their own whenever
 * the site's folder has no `robots.txt`, so neither WordPress's default nor
 * the SEO tab's text is ever seen. With "Also write it as a file" on, the kit
 * writes what WordPress would serve to `robots.txt` in the site's folder, and
 * the server sends that.
 *
 * - **Exactly what WordPress serves.** The text is core's `do_robots()`
 *   output, captured, so the SEO tab's box, the Sitemap line, the WooCommerce
 *   lines and any other plugin's `robots_txt` filter all land in it, under a
 *   first comment line saying where to change it.
 * - **Kept current.** Rewritten whenever the SEO settings, the module list,
 *   the search engine visibility setting or the site address change (through
 *   any write path), and checked against the wanted text at most once an hour
 *   on admin pages, for changes no option records (a plugin's filter).
 * - **Only the kit's own file.** A `robots.txt` without the kit's first line
 *   is never changed or removed: the tab says one is there.
 * - **Removed** when the setting or the SEO module is switched off, and on
 *   deactivation and uninstall, so the site's own answer comes back.
 * - **Not written** on a multisite network (the folder is shared) or when the
 *   folder or file can't be written; the tab says why.
 * - **Checked.** After a write, one request to `/robots.txt` shows whether
 *   the server sends the file. The result is kept and shown.
 *
 * @package TGD_Site_Kit
 */

namespace TGD_Site_Kit\SEO;

defined( 'ABSPATH' ) || exit;

const ROBOTS_FILE_OPTION  = 'tgdsk_seo_robots_file';
const ROBOTS_FILE_MARK    = '# Written by TGD Site Kit from Settings > TGD Site Kit > SEO. Change it there: edits here are replaced.';
const ROBOTS_FILE_RECHECK = 'tgdsk_seo_robots_file_recheck';

/**
 * The file's path: the site's root folder, where core keeps .htaccess.
 *
 * @return string
 */
function robots_file_path() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	return get_home_path() . 'robots.txt';
}

/**
 * Whether the file should be there now.
 *
 * @return bool
 */
function robots_file_wanted() {
	return \TGD_Site_Kit\is_enabled( 'seo' ) && ! empty( settings()['robots']['file'] );
}

/**
 * Whether text is a file the kit wrote.
 *
 * @param string $text File contents.
 * @return bool
 */
function is_kit_robots_file( $text ) {
	return str_starts_with( ltrim( (string) $text, "\xEF\xBB\xBF" ), ROBOTS_FILE_MARK );
}

/**
 * What WordPress serves at /robots.txt now, from core's own routine.
 *
 * @return string
 */
function served_robots_txt() {
	$had_type = false;
	if ( ! headers_sent() ) {
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$had_type = true;
			}
		}
	}
	if ( ! has_filter( 'robots_txt', __NAMESPACE__ . '\\filter_robots_txt' ) ) {
		add_filter( 'robots_txt', __NAMESPACE__ . '\\filter_robots_txt', 100, 2 ); // The module was switched on in this request.
	}
	ob_start();
	do_robots();
	$text = (string) ob_get_clean();
	if ( ! $had_type && ! headers_sent() ) {
		header_remove( 'Content-Type' ); // do_robots() set it for a robots.txt response; this one isn't.
	}
	return $text;
}

/**
 * The file's whole text: the kit's line, then WordPress's robots.txt.
 *
 * @return string
 */
function robots_file_text() {
	$body = str_replace( "\r\n", "\n", served_robots_txt() );
	return ROBOTS_FILE_MARK . "\n" . rtrim( $body, "\n" ) . "\n";
}

/**
 * Why the file can't be written or removed here, or '' when it can.
 *
 * @return string `multisite`, `foreign_file` or `not_writable`.
 */
function robots_file_blocker() {
	if ( is_multisite() ) {
		return 'multisite';
	}
	$path = robots_file_path();
	if ( file_exists( $path ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		if ( ! is_kit_robots_file( (string) file_get_contents( $path ) ) ) {
			return 'foreign_file';
		}
		return wp_is_writable( $path ) ? '' : 'not_writable';
	}
	return wp_is_writable( dirname( $path ) ) ? '' : 'not_writable';
}

/**
 * The stored state.
 *
 * @return array
 */
function robots_file_state() {
	$s = get_option( ROBOTS_FILE_OPTION, array() );
	return wp_parse_args(
		is_array( $s ) ? $s : array(),
		array(
			'wanted'  => false,
			'present' => false, // The kit's file is in the folder.
			'hash'    => '', // md5 of the text written.
			'reason'  => '',
			'error'   => '',
			'written' => 0,
			'check'   => null,
		)
	);
}

/**
 * Write or remove the file to match the settings, and check when asked.
 *
 * @param bool $check Request /robots.txt after writing.
 * @return array The new state.
 */
function sync_robots_file( $check = true ) {
	$wanted = robots_file_wanted();
	$old    = robots_file_state();
	$path   = robots_file_path();
	$reason = robots_file_blocker();
	$error  = '';
	$text   = $wanted ? robots_file_text() : '';

	if ( '' === $reason ) {
		// phpcs:disable WordPress.WP.AlternativeFunctions -- one local file, written whole under a lock.
		if ( $wanted ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
			$now = file_exists( $path ) ? (string) file_get_contents( $path ) : null;
			if ( $now !== $text && false === file_put_contents( $path, $text, LOCK_EX ) ) {
				$error = __( 'robots.txt could not be written.', 'tgd-site-kit' );
			}
		} elseif ( file_exists( $path ) ) {
			wp_delete_file( $path );
			if ( file_exists( $path ) ) {
				$error = __( 'robots.txt could not be removed.', 'tgd-site-kit' );
			}
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	$on_disk = file_exists( $path ) ? (string) file_get_contents( $path ) : '';
	$present = '' !== $on_disk && is_kit_robots_file( $on_disk );
	$hash    = $present ? md5( $on_disk ) : '';
	$changed = $hash !== $old['hash'];

	if ( ! $wanted && ! $present ) {
		delete_option( ROBOTS_FILE_OPTION );
		return robots_file_state();
	}
	$state = array(
		'wanted'  => $wanted,
		'present' => $present,
		'hash'    => $hash,
		'reason'  => $wanted ? $reason : '',
		'error'   => $error,
		'written' => $changed ? time() : (int) $old['written'],
		'check'   => $changed || ! $present ? null : $old['check'],
	);
	if ( $present && $check ) {
		$state['check'] = check_robots_file( $on_disk );
	}
	update_option( ROBOTS_FILE_OPTION, $state, false );
	set_transient( ROBOTS_FILE_RECHECK, 1, HOUR_IN_SECONDS );
	return $state;
}

/**
 * Ask the site for /robots.txt and compare it with the file.
 *
 * @param string $expected The file's text.
 * @return array{time: int, result: string, detail: string}
 */
function check_robots_file( $expected ) {
	$response = wp_remote_get(
		home_url( '/robots.txt' ),
		array(
			'timeout'     => 10,
			'redirection' => 0,
			'sslverify'   => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's filter.
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		)
	);
	$out      = array(
		'time'   => time(),
		'result' => 'failed',
		'detail' => '',
	);
	if ( is_wp_error( $response ) ) {
		$out['detail'] = $response->get_error_message();
		return $out;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$norm = fn( $t ) => trim( str_replace( "\r\n", "\n", ltrim( (string) $t, "\xEF\xBB\xBF" ) ) );
	if ( 200 !== $code ) {
		$out['detail'] = (string) $code;
	} elseif ( $norm( wp_remote_retrieve_body( $response ) ) === $norm( $expected ) ) {
		$out['result'] = 'ok';
	} else {
		$out['result'] = 'different';
		$out['detail'] = substr( $norm( wp_remote_retrieve_body( $response ) ), 0, 300 );
	}
	return $out;
}

/**
 * Sync once, at the end of a request that changed something the file
 * depends on.
 */
function queue_robots_file_sync() {
	if ( ! has_action( 'shutdown', __NAMESPACE__ . '\\run_queued_robots_file_sync' ) ) {
		add_action( 'shutdown', __NAMESPACE__ . '\\run_queued_robots_file_sync' );
	}
}

/**
 * The queued sync, unless the request already made one. Only when there is
 * something to do: the setting is on, or the kit's file is there.
 */
function run_queued_robots_file_sync() {
	if ( did_action( 'tgdsk_seo_robots_file_synced' ) ) {
		return;
	}
	settings( true );
	if ( robots_file_wanted() || robots_file_state()['present'] ) {
		sync_robots_file( true );
	}
}

/**
 * A sync made for this request (so the queued one is skipped).
 *
 * @return array
 */
function sync_robots_file_now() {
	$state = sync_robots_file( true );
	do_action( 'tgdsk_seo_robots_file_synced' );
	return $state;
}

/**
 * Safety net on admin pages, at most once an hour: the file is rewritten
 * when WordPress's robots.txt no longer matches it (a filter changed, a
 * plugin was switched on), or written when it's wanted and missing.
 */
function reconcile_robots_file() {
	if ( wp_doing_ajax() || get_transient( ROBOTS_FILE_RECHECK ) ) {
		return;
	}
	$state = robots_file_state();
	if ( ! robots_file_wanted() && ! $state['present'] ) {
		return;
	}
	set_transient( ROBOTS_FILE_RECHECK, 1, HOUR_IN_SECONDS );
	$wanted = robots_file_wanted() ? md5( robots_file_text() ) : '';
	if ( $wanted !== $state['hash'] ) {
		queue_robots_file_sync();
	}
}

/**
 * Take the kit's file out, whatever the settings say: deactivation.
 */
function remove_robots_file() {
	if ( is_multisite() ) {
		return;
	}
	$path = robots_file_path();
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
	if ( file_exists( $path ) && is_kit_robots_file( (string) file_get_contents( $path ) ) ) {
		wp_delete_file( $path );
	}
	delete_option( ROBOTS_FILE_OPTION );
	delete_transient( ROBOTS_FILE_RECHECK );
}

/**
 * The status line under the setting.
 */
function render_robots_file_status() {
	$state = robots_file_state();
	$line  = '';
	$class = 'description';
	if ( 'foreign_file' === robots_file_blocker() ) {
		$line  = __( 'A robots.txt the kit didn’t write is in the site’s folder, and the server sends that instead of WordPress’s. The kit won’t change or remove it: delete it (or merge its lines into the box above) and save to have the kit write its own.', 'tgd-site-kit' );
		$class = 'notice notice-warning inline';
	} elseif ( ! $state['wanted'] ) {
		return;
	} elseif ( 'multisite' === $state['reason'] ) {
		$line = __( 'Not written: on a multisite network the folder is shared by every site.', 'tgd-site-kit' );
	} elseif ( 'not_writable' === $state['reason'] ) {
		$line  = __( 'Not written: WordPress can’t write to the site’s folder.', 'tgd-site-kit' );
		$class = 'notice notice-warning inline';
	} elseif ( '' !== $state['error'] ) {
		$line  = $state['error'];
		$class = 'notice notice-error inline';
	} elseif ( $state['present'] ) {
		$check = $state['check'];
		$when  = $state['written'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['written'] ) : '';
		if ( ! $check ) {
			/* translators: %s: date and time */
			$line = sprintf( __( 'Written %s; not checked yet.', 'tgd-site-kit' ), $when );
		} elseif ( 'ok' === $check['result'] ) {
			/* translators: %s: date and time */
			$line = sprintf( __( 'Written %s, and /robots.txt serves it.', 'tgd-site-kit' ), $when );
		} elseif ( 'different' === $check['result'] ) {
			/* translators: %s: the start of what the server sent */
			$line  = sprintf( __( 'Written, but /robots.txt still answers with something else (a cache, or the host): %s', 'tgd-site-kit' ), $check['detail'] );
			$class = 'notice notice-warning inline';
		} else {
			/* translators: %s: error or HTTP status */
			$line  = sprintf( __( 'Written, but /robots.txt couldn’t be checked from here: %s', 'tgd-site-kit' ), $check['detail'] );
			$class = 'notice notice-warning inline';
		}
	}
	if ( '' === $line ) {
		return;
	}
	if ( 'description' === $class ) {
		echo '<p class="description">' . esc_html( $line ) . '</p>';
	} else {
		echo '<div class="' . esc_attr( $class ) . '"><p>' . esc_html( $line ) . '</p></div>';
	}
}

foreach ( array( OPTION, \TGD_Site_Kit\MODULES_OPTION, 'blog_public', 'home', 'siteurl' ) as $tgdsk_option ) {
	add_action( "update_option_{$tgdsk_option}", __NAMESPACE__ . '\\queue_robots_file_sync' );
	add_action( "add_option_{$tgdsk_option}", __NAMESPACE__ . '\\queue_robots_file_sync' );
	add_action( "delete_option_{$tgdsk_option}", __NAMESPACE__ . '\\queue_robots_file_sync' );
}
unset( $tgdsk_option );
add_action( 'admin_init', __NAMESPACE__ . '\\reconcile_robots_file' );
