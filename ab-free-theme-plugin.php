<?php
/**
 * Plugin Name:       AB Free Theme Plugin
 * Description:       Searchable catalog of WordPress themes and plugins with a free request system: visitors request an item, the admin uploads the ZIP once, and the system emails a private expiring download link. Repeat requests for the same item are delivered automatically from the file library.
 * Version:           1.2.0
 * Author:            AB Siddik Shakib
 * Author URI:        https://absiddikshakib.com/
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Text Domain:       ab-free-theme-plugin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ABFTP_VERSION', '1.2.0' );
define( 'ABFTP_DIR', plugin_dir_path( __FILE__ ) );
define( 'ABFTP_URL', plugin_dir_url( __FILE__ ) );

class AB_Free_Theme_Plugin {

	const OPTION = 'abftp_settings';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ) );
		add_shortcode( 'ab_free_theme_plugin', array( __CLASS__, 'shortcode' ) );

		add_action( 'wp_ajax_abftp_request', array( __CLASS__, 'ajax_request' ) );
		add_action( 'wp_ajax_nopriv_abftp_request', array( __CLASS__, 'ajax_request' ) );

		add_action( 'admin_post_abftp_verify', array( __CLASS__, 'handle_verify' ) );
		add_action( 'admin_post_nopriv_abftp_verify', array( __CLASS__, 'handle_verify' ) );
		add_action( 'admin_post_abftp_download', array( __CLASS__, 'handle_download' ) );
		add_action( 'admin_post_nopriv_abftp_download', array( __CLASS__, 'handle_download' ) );

		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_abftp_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_abftp_action', array( __CLASS__, 'handle_admin_action' ) );
		add_action( 'admin_post_abftp_export', array( __CLASS__, 'handle_export' ) );
		add_action( 'admin_post_abftp_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );

		add_action( 'abftp_daily_cleanup', array( __CLASS__, 'cleanup' ) );
	}

	/* ------------------------------------------------------------- setup */

	public static function activate() {
		self::create_tables();
		self::private_dir();
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults() );
		}
		if ( ! wp_next_scheduled( 'abftp_daily_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'abftp_daily_cleanup' );
		}
		update_option( 'abftp_db_version', ABFTP_VERSION );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( 'abftp_daily_cleanup' );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'abftp_db_version' ) !== ABFTP_VERSION ) {
			self::create_tables();
			update_option( 'abftp_db_version', ABFTP_VERSION );
		}
	}

	private static function defaults() {
		return array(
			'notify_email'   => get_option( 'admin_email' ),
			'expiry_days'    => 7,
			'max_downloads'  => 5,
			'auto_deliver'   => 1,
			'max_per_person' => 3,
			'page_slug'      => 'free-theme-plugin',
		);
	}

	public static function settings() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	private static function tables() {
		global $wpdb;
		return array(
			'requests' => $wpdb->prefix . 'abftp_requests',
			'files'    => $wpdb->prefix . 'abftp_files',
		);
	}

	private static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t       = self::tables();
		$charset = $wpdb->get_charset_collate();

		dbDelta( "CREATE TABLE {$t['requests']} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			item_slug VARCHAR(200) NOT NULL,
			item_name VARCHAR(500) NOT NULL,
			category VARCHAR(20) NOT NULL DEFAULT 'plugin',
			user_name VARCHAR(150) NOT NULL,
			email VARCHAR(200) NOT NULL,
			whatsapp VARCHAR(50) NOT NULL DEFAULT '',
			message TEXT NULL,
			status VARCHAR(30) NOT NULL DEFAULT 'pending_verification',
			verify_token_hash CHAR(64) NOT NULL DEFAULT '',
			verify_expires DATETIME NULL,
			download_token_hash CHAR(64) NOT NULL DEFAULT '',
			download_expires DATETIME NULL,
			download_count INT(11) NOT NULL DEFAULT 0,
			file_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			ip VARCHAR(64) NOT NULL DEFAULT '',
			user_agent VARCHAR(500) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			verified_at DATETIME NULL,
			fulfilled_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY item_slug (item_slug),
			KEY email (email),
			KEY verify_token_hash (verify_token_hash),
			KEY download_token_hash (download_token_hash)
		) $charset;" );

		dbDelta( "CREATE TABLE {$t['files']} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			item_slug VARCHAR(200) NOT NULL,
			item_name VARCHAR(500) NOT NULL,
			file_path VARCHAR(500) NOT NULL,
			original_name VARCHAR(500) NOT NULL DEFAULT '',
			file_size BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			uploaded_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY item_slug (item_slug)
		) $charset;" );
	}

	/** Protected upload directory inside wp-content/uploads (deny-all rules). */
	public static function private_dir() {
		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'abftp-private';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents( $htaccess, "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$webconfig = $dir . '/web.config';
		if ( ! file_exists( $webconfig ) ) {
			file_put_contents( $webconfig, '<?xml version="1.0" encoding="UTF-8"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$index = $dir . '/index.html';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	/* ----------------------------------------------------------- catalog */

	private static function catalog() {
		static $catalog = null;
		if ( null === $catalog ) {
			$path    = ABFTP_DIR . 'assets/catalog.json';
			$decoded = file_exists( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$catalog = is_array( $decoded ) ? $decoded : array();
		}
		return $catalog;
	}

	private static function catalog_item( $slug ) {
		foreach ( self::catalog() as $item ) {
			if ( isset( $item['s'] ) && $item['s'] === $slug ) {
				return $item;
			}
		}
		return null;
	}

	/* --------------------------------------------------------- shortcode */

	public static function shortcode() {
		wp_enqueue_style( 'abftp', ABFTP_URL . 'assets/search.css', array(), ABFTP_VERSION );
		wp_enqueue_script( 'abftp', ABFTP_URL . 'assets/search.js', array(), ABFTP_VERSION, true );
		wp_localize_script(
			'abftp',
			'ABFTP',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'abftp_request' ),
				'catalogUrl' => ABFTP_URL . 'assets/catalog.json?ver=' . ABFTP_VERSION,
			)
		);

		$notice = '';
		if ( isset( $_GET['abftp'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$code    = sanitize_key( wp_unslash( $_GET['abftp'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$notices = array(
				'verified' => __( 'Email verified. Your request is now with us — check your inbox, the download link will arrive by email.', 'ab-free-theme-plugin' ),
				'delivered' => __( 'Email verified and your file is ready — the private download link has been sent to your email.', 'ab-free-theme-plugin' ),
				'expired'  => __( 'That verification link has expired. Please search and request the item again.', 'ab-free-theme-plugin' ),
				'limit'    => __( 'You have reached the free limit of 3 files per person. Please contact us if you need more help with your website.', 'ab-free-theme-plugin' ),
				'invalid'  => __( 'That link is not valid. Please search and request the item again.', 'ab-free-theme-plugin' ),
			);
			if ( isset( $notices[ $code ] ) ) {
				$notice = '<div class="abftp-notice" role="status">' . esc_html( $notices[ $code ] ) . '</div>';
			}
		}

		ob_start();
		?>
		<div class="abftp" id="abftp-app">
			<?php echo $notice; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
			<div class="abftp-searchbar">
				<input type="search" id="abftp-q" class="abftp-input" autocomplete="off"
					placeholder="<?php esc_attr_e( 'Search themes & plugins… e.g. Elementor Pro, Astra, WooCommerce', 'ab-free-theme-plugin' ); ?>"
					aria-label="<?php esc_attr_e( 'Search themes and plugins', 'ab-free-theme-plugin' ); ?>">
				<div class="abftp-filters" role="group" aria-label="<?php esc_attr_e( 'Category filter', 'ab-free-theme-plugin' ); ?>">
					<button type="button" class="abftp-chip is-active" data-cat="all"><?php esc_html_e( 'All', 'ab-free-theme-plugin' ); ?></button>
					<button type="button" class="abftp-chip" data-cat="theme"><?php esc_html_e( 'Themes', 'ab-free-theme-plugin' ); ?></button>
					<button type="button" class="abftp-chip" data-cat="plugin"><?php esc_html_e( 'Plugins', 'ab-free-theme-plugin' ); ?></button>
					<span class="abftp-count" id="abftp-count" aria-live="polite"><?php esc_html_e( 'Loading catalog…', 'ab-free-theme-plugin' ); ?></span>
				</div>
			</div>
			<div class="abftp-status" id="abftp-status"></div>
			<ul class="abftp-results" id="abftp-results"></ul>
			<div class="abftp-pager" id="abftp-pager" hidden>
				<button type="button" id="abftp-prev">&larr; <?php esc_html_e( 'Prev', 'ab-free-theme-plugin' ); ?></button>
				<span id="abftp-pageinfo"></span>
				<button type="button" id="abftp-next"><?php esc_html_e( 'Next', 'ab-free-theme-plugin' ); ?> &rarr;</button>
			</div>

			<div class="abftp-modal" id="abftp-modal" hidden>
				<div class="abftp-modal-backdrop" data-abftp-close></div>
				<div class="abftp-modal-card" role="dialog" aria-modal="true" aria-labelledby="abftp-modal-title">
					<button type="button" class="abftp-modal-x" data-abftp-close aria-label="<?php esc_attr_e( 'Close', 'ab-free-theme-plugin' ); ?>">&times;</button>
					<h3 id="abftp-modal-title"><?php esc_html_e( 'Request this file — free', 'ab-free-theme-plugin' ); ?></h3>
					<p class="abftp-modal-item" id="abftp-modal-item"></p>
					<form id="abftp-form">
						<input type="hidden" id="abftp-item-slug" name="item_slug">
						<label><?php esc_html_e( 'Your name', 'ab-free-theme-plugin' ); ?> *
							<input type="text" name="user_name" required maxlength="150" autocomplete="name">
						</label>
						<label><?php esc_html_e( 'Email (download link will be sent here)', 'ab-free-theme-plugin' ); ?> *
							<input type="email" name="email" required maxlength="200" autocomplete="email">
						</label>
						<label><?php esc_html_e( 'WhatsApp number (optional)', 'ab-free-theme-plugin' ); ?>
							<input type="tel" name="whatsapp" maxlength="50" autocomplete="tel">
						</label>
						<label><?php esc_html_e( 'Message (optional)', 'ab-free-theme-plugin' ); ?>
							<textarea name="message" rows="3" maxlength="2000"></textarea>
						</label>
						<label class="abftp-hp" aria-hidden="true"><?php esc_html_e( 'Leave this field empty', 'ab-free-theme-plugin' ); ?>
							<input type="text" name="website" tabindex="-1" autocomplete="off">
						</label>
						<button type="submit" class="abftp-submit" id="abftp-submit"><?php esc_html_e( 'Send free request', 'ab-free-theme-plugin' ); ?></button>
						<p class="abftp-form-msg" id="abftp-form-msg" aria-live="polite"></p>
						<p class="abftp-fine"><?php esc_html_e( 'No payment, no account. Maximum 3 free files per person. We email you a confirmation link first, then your private download link.', 'ab-free-theme-plugin' ); ?></p>
					</form>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/* ------------------------------------------------------------ helpers */

	private static function page_url( $args = array() ) {
		$s   = self::settings();
		$url = home_url( '/' . trim( (string) $s['page_slug'], '/' ) . '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	private static function token() {
		return bin2hex( random_bytes( 32 ) );
	}

	private static function hash_token( $token ) {
		return hash( 'sha256', (string) $token );
	}

	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( $ip, 0, 64 );
	}

	private static function rate_limited( $key, $limit ) {
		$transient = 'abftp_rl_' . md5( $key );
		$count     = (int) get_transient( $transient );
		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $transient, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	/** Extra allowance granted by the admin for one email (beyond the per-person limit). */
	private static function allowance( $email ) {
		$allowances = (array) get_option( 'abftp_allowances', array() );
		return isset( $allowances[ strtolower( $email ) ] ) ? (int) $allowances[ strtolower( $email ) ] : 0;
	}

	public static function person_limit( $email ) {
		$s = self::settings();
		return max( 1, (int) $s['max_per_person'] ) + self::allowance( $email );
	}

	/**
	 * Count counted requests (verified pending + delivered) per identifier.
	 * A person is tracked by email, IP and WhatsApp number, so changing
	 * only the email does not reset the limit.
	 */
	private static function person_counts( $email, $ip, $whatsapp, $exclude_id = 0 ) {
		global $wpdb;
		$t = self::tables();
		$counts = array( 'email' => 0, 'ip' => 0, 'whatsapp' => 0 );
		$base = "SELECT COUNT(*) FROM {$t['requests']} WHERE status IN ('pending','fulfilled') AND id <> %d AND ";
		$counts['email'] = (int) $wpdb->get_var( $wpdb->prepare( $base . 'email = %s', $exclude_id, $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $ip ) {
			$counts['ip'] = (int) $wpdb->get_var( $wpdb->prepare( $base . 'ip = %s', $exclude_id, $ip ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$digits = preg_replace( '/\D+/', '', (string) $whatsapp );
		if ( strlen( $digits ) >= 7 ) {
			$counts['whatsapp'] = (int) $wpdb->get_var( $wpdb->prepare( $base . "REPLACE(REPLACE(REPLACE(whatsapp,' ',''),'-',''),'+','') = %s", $exclude_id, $digits ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $counts;
	}

	private static function over_limit( $email, $ip, $whatsapp, $exclude_id = 0 ) {
		$counts = self::person_counts( $email, $ip, $whatsapp, $exclude_id );
		return max( $counts ) >= self::person_limit( $email );
	}

	private static function mail( $to, $subject, $body ) {
		$s       = self::settings();
		$headers = array();
		if ( is_email( $s['notify_email'] ) ) {
			$headers[] = 'Reply-To: ' . $s['notify_email'];
		}
		return wp_mail( $to, $subject, $body, $headers );
	}

	private static function get_request( $id ) {
		global $wpdb;
		$t = self::tables();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['requests']} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function get_file_for_slug( $slug ) {
		global $wpdb;
		$t = self::tables();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['files']} WHERE item_slug = %s", $slug ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Mark a verified request fulfilled and email its private download link. */
	private static function fulfill( $request, $file ) {
		global $wpdb;
		$t     = self::tables();
		$s     = self::settings();
		$token = self::token();
		$days  = max( 1, (int) $s['expiry_days'] );

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t['requests'],
			array(
				'status'              => 'fulfilled',
				'file_id'             => (int) $file->id,
				'download_token_hash' => self::hash_token( $token ),
				'download_expires'    => gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ),
				'download_count'      => 0,
				'fulfilled_at'        => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $request->id )
		);

		$link    = add_query_arg(
			array(
				'action' => 'abftp_download',
				'token'  => $token,
			),
			admin_url( 'admin-post.php' )
		);
		$subject = sprintf(
			/* translators: %s: item name */
			__( 'Your free download: %s', 'ab-free-theme-plugin' ),
			$request->item_name
		);
		$body = sprintf(
			/* translators: 1: user name, 2: item name, 3: download link, 4: expiry days, 5: max downloads, 6: site name */
			__( "Hi %1\$s,\n\nYour free file is ready: %2\$s\n\nDownload it here:\n%3\$s\n\nThis private link works for %4\$d days and up to %5\$d downloads. Please do not share it.\n\nNeed it installed or customized on your website? Just reply to this email.\n\n— %6\$s", 'ab-free-theme-plugin' ),
			$request->user_name,
			$request->item_name,
			$link,
			$days,
			max( 1, (int) $s['max_downloads'] ),
			get_bloginfo( 'name' )
		);
		return self::mail( $request->email, $subject, $body );
	}

	private static function notify_admin( $request ) {
		$s = self::settings();
		if ( ! is_email( $s['notify_email'] ) ) {
			return false;
		}
		$admin_link = admin_url( 'admin.php?page=abftp-requests&request=' . (int) $request->id );
		$source     = 'https://worldpressit.com/downloads/' . $request->item_slug . '/';
		$subject    = sprintf(
			/* translators: %s: item name */
			__( 'New free file request: %s', 'ab-free-theme-plugin' ),
			$request->item_name
		);
		$body = sprintf(
			/* translators: 1: item, 2: category, 3: name, 4: email, 5: whatsapp, 6: message, 7: source link, 8: admin link */
			__( "A visitor requested a free file.\n\nItem: %1\$s (%2\$s)\nName: %3\$s\nEmail: %4\$s\nWhatsApp: %5\$s\nMessage: %6\$s\n\nSource listing: %7\$s\n\nUpload the ZIP here and the system will email the download link automatically:\n%8\$s", 'ab-free-theme-plugin' ),
			$request->item_name,
			$request->category,
			$request->user_name,
			$request->email,
			$request->whatsapp ? $request->whatsapp : '-',
			$request->message ? $request->message : '-',
			$source,
			$admin_link
		);
		return self::mail( $s['notify_email'], $subject, $body );
	}

	/* ------------------------------------------------------ public actions */

	public static function ajax_request() {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'abftp_request' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please reload the page and try again.', 'ab-free-theme-plugin' ) ), 403 );
		}
		// Honeypot: bots fill the hidden field.
		if ( ! empty( $_POST['website'] ) ) {
			wp_send_json_success( array( 'message' => __( 'Request received. Please check your email to confirm.', 'ab-free-theme-plugin' ) ) );
		}

		$slug      = isset( $_POST['item_slug'] ) ? sanitize_title( wp_unslash( $_POST['item_slug'] ) ) : '';
		$user_name = isset( $_POST['user_name'] ) ? sanitize_text_field( wp_unslash( $_POST['user_name'] ) ) : '';
		$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$whatsapp  = isset( $_POST['whatsapp'] ) ? sanitize_text_field( wp_unslash( $_POST['whatsapp'] ) ) : '';
		$message   = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';

		$item = $slug ? self::catalog_item( $slug ) : null;
		if ( ! $item ) {
			wp_send_json_error( array( 'message' => __( 'That item was not found in the catalog. Please search again.', 'ab-free-theme-plugin' ) ), 400 );
		}
		if ( '' === $user_name || ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter your name and a valid email address.', 'ab-free-theme-plugin' ) ), 400 );
		}
		if ( self::rate_limited( 'ip:' . self::client_ip(), 10 ) || self::rate_limited( 'email:' . strtolower( $email ), 5 ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please try again in an hour.', 'ab-free-theme-plugin' ) ), 429 );
		}

		if ( self::over_limit( $email, self::client_ip(), $whatsapp ) ) {
			wp_send_json_error( array( 'message' => __( 'You have reached the free limit of 3 files per person. Please contact us if you need more help with your website.', 'ab-free-theme-plugin' ) ), 403 );
		}

		global $wpdb;
		$t = self::tables();

		// Reuse a still-open request for the same email + item instead of duplicating.
		$existing = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"SELECT * FROM {$t['requests']} WHERE email = %s AND item_slug = %s AND status IN ('pending_verification','pending') ORDER BY id DESC LIMIT 1",
				$email,
				$slug
			)
		);

		$token = self::token();
		$data  = array(
			'item_slug'         => $slug,
			'item_name'         => $item['n'],
			'category'          => $item['c'],
			'user_name'         => $user_name,
			'email'             => $email,
			'whatsapp'          => $whatsapp,
			'message'           => $message,
			'status'            => 'pending_verification',
			'verify_token_hash' => self::hash_token( $token ),
			'verify_expires'    => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ),
			'ip'                => self::client_ip(),
			'user_agent'        => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 500 ) : '',
		);

		if ( $existing ) {
			$wpdb->update( $t['requests'], $data, array( 'id' => (int) $existing->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$request_id = (int) $existing->id;
		} else {
			$data['created_at'] = current_time( 'mysql', true );
			$wpdb->insert( $t['requests'], $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$request_id = (int) $wpdb->insert_id;
		}
		if ( ! $request_id ) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong saving your request. Please try again.', 'ab-free-theme-plugin' ) ), 500 );
		}

		$verify_link = add_query_arg(
			array(
				'action' => 'abftp_verify',
				'token'  => $token,
			),
			admin_url( 'admin-post.php' )
		);
		$subject = sprintf(
			/* translators: %s: item name */
			__( 'Confirm your free request: %s', 'ab-free-theme-plugin' ),
			$item['n']
		);
		$body = sprintf(
			/* translators: 1: user name, 2: item name, 3: verify link, 4: site name */
			__( "Hi %1\$s,\n\nYou requested this free file: %2\$s\n\nPlease confirm your email address by opening this link (valid for 48 hours):\n%3\$s\n\nAfter confirmation we will prepare your file and email you a private download link. No payment needed.\n\nIf you did not request this, ignore this email.\n\n— %4\$s", 'ab-free-theme-plugin' ),
			$user_name,
			$item['n'],
			$verify_link,
			get_bloginfo( 'name' )
		);
		$sent = self::mail( $email, $subject, $body );

		wp_send_json_success(
			array(
				'message' => $sent
					? __( 'Request received. Please check your email and click the confirmation link — then we will send your download link.', 'ab-free-theme-plugin' )
					: __( 'Request saved, but the confirmation email could not be sent. Please contact us so we can help.', 'ab-free-theme-plugin' ),
			)
		);
	}

	public static function handle_verify() {
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $token ) {
			wp_safe_redirect( self::page_url( array( 'abftp' => 'invalid' ) ) );
			exit;
		}
		global $wpdb;
		$t       = self::tables();
		$request = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$t['requests']} WHERE verify_token_hash = %s LIMIT 1", self::hash_token( $token ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		if ( ! $request || 'pending_verification' !== $request->status ) {
			wp_safe_redirect( self::page_url( array( 'abftp' => 'invalid' ) ) );
			exit;
		}
		if ( $request->verify_expires && strtotime( $request->verify_expires . ' UTC' ) < time() ) {
			$wpdb->update( $t['requests'], array( 'status' => 'expired' ), array( 'id' => (int) $request->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_safe_redirect( self::page_url( array( 'abftp' => 'expired' ) ) );
			exit;
		}

		if ( self::over_limit( $request->email, $request->ip, $request->whatsapp, (int) $request->id ) ) {
			$wpdb->update( $t['requests'], array( 'status' => 'limit_reached', 'verify_token_hash' => '' ), array( 'id' => (int) $request->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			wp_safe_redirect( self::page_url( array( 'abftp' => 'limit' ) ) );
			exit;
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$t['requests'],
			array(
				'status'            => 'pending',
				'verify_token_hash' => '',
				'verified_at'       => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $request->id )
		);
		$request = self::get_request( (int) $request->id );

		$s    = self::settings();
		$file = self::get_file_for_slug( $request->item_slug );
		if ( $file && ! empty( $s['auto_deliver'] ) && file_exists( $file->file_path ) ) {
			self::fulfill( $request, $file );
			wp_safe_redirect( self::page_url( array( 'abftp' => 'delivered' ) ) );
			exit;
		}

		self::notify_admin( $request );
		wp_safe_redirect( self::page_url( array( 'abftp' => 'verified' ) ) );
		exit;
	}

	public static function handle_download() {
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $token ) {
			wp_die( esc_html__( 'Invalid download link.', 'ab-free-theme-plugin' ), '', array( 'response' => 403 ) );
		}
		global $wpdb;
		$t       = self::tables();
		$request = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$t['requests']} WHERE download_token_hash = %s LIMIT 1", self::hash_token( $token ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$s = self::settings();
		if ( ! $request || 'fulfilled' !== $request->status ) {
			wp_die( esc_html__( 'This download link is not valid. Please request the file again.', 'ab-free-theme-plugin' ), '', array( 'response' => 403 ) );
		}
		if ( $request->download_expires && strtotime( $request->download_expires . ' UTC' ) < time() ) {
			wp_die( esc_html__( 'This download link has expired. Please request the file again and we will send a fresh link.', 'ab-free-theme-plugin' ), '', array( 'response' => 410 ) );
		}
		if ( (int) $request->download_count >= max( 1, (int) $s['max_downloads'] ) ) {
			wp_die( esc_html__( 'This download link has reached its download limit. Please request the file again.', 'ab-free-theme-plugin' ), '', array( 'response' => 403 ) );
		}
		$file = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['files']} WHERE id = %d", (int) $request->file_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $file || ! file_exists( $file->file_path ) ) {
			wp_die( esc_html__( 'The file is no longer available. Please request it again.', 'ab-free-theme-plugin' ), '', array( 'response' => 404 ) );
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$t['requests']} SET download_count = download_count + 1 WHERE id = %d", (int) $request->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$filename = $file->original_name ? $file->original_name : basename( $file->file_path );
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'Content-Length: ' . filesize( $file->file_path ) );
		$handle = fopen( $file->file_path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $handle ) {
			while ( ! feof( $handle ) ) {
				echo fread( $handle, 8192 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped,WordPress.WP.AlternativeFunctions
				flush();
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		exit;
	}

	public static function cleanup() {
		global $wpdb;
		$t = self::tables();
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "UPDATE {$t['requests']} SET status = 'expired' WHERE status = 'pending_verification' AND verify_expires < %s", gmdate( 'Y-m-d H:i:s' ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/* --------------------------------------------------------------- admin */

	public static function admin_menu() {
		global $wpdb;
		$t       = self::tables();
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['requests']} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$badge   = $pending ? ' <span class="awaiting-mod">' . number_format_i18n( $pending ) . '</span>' : '';

		add_menu_page(
			__( 'Free Theme Plugin', 'ab-free-theme-plugin' ),
			__( 'Free Theme Plugin', 'ab-free-theme-plugin' ) . $badge,
			'manage_options',
			'abftp-requests',
			array( __CLASS__, 'admin_requests_page' ),
			'dashicons-download',
			26
		);
		add_submenu_page( 'abftp-requests', __( 'Requests', 'ab-free-theme-plugin' ), __( 'Requests', 'ab-free-theme-plugin' ), 'manage_options', 'abftp-requests', array( __CLASS__, 'admin_requests_page' ) );
		add_submenu_page( 'abftp-requests', __( 'File Library', 'ab-free-theme-plugin' ), __( 'File Library', 'ab-free-theme-plugin' ), 'manage_options', 'abftp-library', array( __CLASS__, 'admin_library_page' ) );
		add_submenu_page( 'abftp-requests', __( 'Tracking', 'ab-free-theme-plugin' ), __( 'Tracking', 'ab-free-theme-plugin' ), 'manage_options', 'abftp-tracking', array( __CLASS__, 'admin_tracking_page' ) );
		add_submenu_page( 'abftp-requests', __( 'Import / Export', 'ab-free-theme-plugin' ), __( 'Import / Export', 'ab-free-theme-plugin' ), 'manage_options', 'abftp-import-export', array( __CLASS__, 'admin_import_export_page' ) );
		add_submenu_page( 'abftp-requests', __( 'Settings', 'ab-free-theme-plugin' ), __( 'Settings', 'ab-free-theme-plugin' ), 'manage_options', 'abftp-settings', array( __CLASS__, 'admin_settings_page' ) );
	}

	public static function admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'abftp' ) ) {
			return;
		}
		wp_add_inline_style( 'common', '.abftp-status{padding:2px 8px;border-radius:999px;font-size:12px;font-weight:600}.abftp-status-pending{background:#fef3c7}.abftp-status-fulfilled{background:#d1fae5}.abftp-status-pending_verification{background:#e0e7ff}.abftp-status-rejected,.abftp-status-expired,.abftp-status-limit_reached{background:#fee2e2}.abftp-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px 20px;margin:16px 0;max-width:860px}' );
	}

	private static function status_label( $status ) {
		$labels = array(
			'pending_verification' => __( 'Waiting email confirm', 'ab-free-theme-plugin' ),
			'pending'              => __( 'Needs file', 'ab-free-theme-plugin' ),
			'fulfilled'            => __( 'Delivered', 'ab-free-theme-plugin' ),
			'rejected'             => __( 'Rejected', 'ab-free-theme-plugin' ),
			'expired'              => __( 'Expired', 'ab-free-theme-plugin' ),
			'limit_reached'        => __( 'Limit reached (3)', 'ab-free-theme-plugin' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	private static function admin_notice() {
		if ( empty( $_GET['abftp_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$messages = array(
			'uploaded'  => __( 'File uploaded. Download link emailed to the requester (and anyone else waiting for this item).', 'ab-free-theme-plugin' ),
			'sent'      => __( 'Download link emailed.', 'ab-free-theme-plugin' ),
			'rejected'  => __( 'Request rejected.', 'ab-free-theme-plugin' ),
			'deleted'   => __( 'Deleted.', 'ab-free-theme-plugin' ),
			'error'     => __( 'Something went wrong. Check the file is a valid ZIP and try again.', 'ab-free-theme-plugin' ),
			'no_file'   => __( 'No file was selected, or the upload exceeded the server limit.', 'ab-free-theme-plugin' ),
			'not_zip'   => __( 'Only .zip files are accepted.', 'ab-free-theme-plugin' ),
			'import_bad_file' => __( 'Import failed: that file is not a valid AB Free Theme Plugin export (.zip, .json or .csv). Nothing was imported.', 'ab-free-theme-plugin' ),
			'import_confirm'  => __( 'Replace all needs the confirmation checkbox ticked. Nothing was imported.', 'ab-free-theme-plugin' ),
		);
		$code = sanitize_key( wp_unslash( $_GET['abftp_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'imported' === $code ) {
			$imp_r = isset( $_GET['imp_r'] ) ? absint( $_GET['imp_r'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$imp_f = isset( $_GET['imp_f'] ) ? absint( $_GET['imp_f'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$imp_s = isset( $_GET['imp_s'] ) ? absint( $_GET['imp_s'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf(
				/* translators: 1: requests imported, 2: files imported, 3: skipped */
				__( 'Import complete: %1$d requests and %2$d library files imported, %3$d skipped (duplicates or invalid).', 'ab-free-theme-plugin' ),
				$imp_r,
				$imp_f,
				$imp_s
			) ) . '</p></div>';
			return;
		}
		if ( isset( $messages[ $code ] ) ) {
			$class = in_array( $code, array( 'error', 'no_file', 'not_zip', 'import_bad_file', 'import_confirm' ), true ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
		}
	}

	public static function admin_requests_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! empty( $_GET['request'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::admin_request_detail( absint( $_GET['request'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		global $wpdb;
		$t      = self::tables();
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per    = 20;

		$where  = array( '1=1' );
		$params = array();
		if ( $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( $search ) {
			$where[]  = '(item_name LIKE %s OR email LIKE %s OR user_name LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$where_sql = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t['requests']} WHERE $where_sql", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$params[]  = $per;
		$params[]  = ( $paged - 1 ) * $per;
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t['requests']} WHERE $where_sql ORDER BY id DESC LIMIT %d OFFSET %d", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		echo '<div class="wrap"><h1>' . esc_html__( 'Free Theme Plugin — Requests', 'ab-free-theme-plugin' ) . '</h1>';
		self::admin_notice();
		$filters = array(
			''                     => __( 'All', 'ab-free-theme-plugin' ),
			'pending'              => __( 'Needs file', 'ab-free-theme-plugin' ),
			'pending_verification' => __( 'Waiting email confirm', 'ab-free-theme-plugin' ),
			'fulfilled'            => __( 'Delivered', 'ab-free-theme-plugin' ),
			'rejected'             => __( 'Rejected', 'ab-free-theme-plugin' ),
		);
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $filters as $key => $label ) {
			$url     = add_query_arg(
				array(
					'page'   => 'abftp-requests',
					'status' => $key,
				),
				admin_url( 'admin.php' )
			);
			$links[] = '<li><a href="' . esc_url( $url ) . '"' . ( $status === $key ? ' class="current"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</ul>';
		echo '<form method="get" style="float:right"><input type="hidden" name="page" value="abftp-requests"><input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search item, name, email', 'ab-free-theme-plugin' ) . '"> <button class="button">' . esc_html__( 'Search', 'ab-free-theme-plugin' ) . '</button></form>';

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Item', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Requester', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Status', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Downloads', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Date (UTC)', 'ab-free-theme-plugin' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No requests yet. When a visitor requests a file from the Free Theme Plugin page, it will appear here.', 'ab-free-theme-plugin' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$view = admin_url( 'admin.php?page=abftp-requests&request=' . (int) $row->id );
			echo '<tr><td><strong>' . esc_html( $row->item_name ) . '</strong><br><small>' . esc_html( ucfirst( $row->category ) ) . '</small></td>';
			echo '<td>' . esc_html( $row->user_name ) . '<br><small>' . esc_html( $row->email ) . '</small></td>';
			echo '<td><span class="abftp-status abftp-status-' . esc_attr( $row->status ) . '">' . esc_html( self::status_label( $row->status ) ) . '</span></td>';
			echo '<td>' . esc_html( (int) $row->download_count ) . '</td>';
			echo '<td>' . esc_html( $row->created_at ) . '</td>';
			echo '<td><a class="button" href="' . esc_url( $view ) . '">' . esc_html__( 'Open', 'ab-free-theme-plugin' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';

		$pages = max( 1, (int) ceil( $total / $per ) );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . esc_html( sprintf( '%d requests', $total ) ) . ' &nbsp;';
			for ( $i = 1; $i <= $pages; $i++ ) {
				$url = add_query_arg(
					array(
						'page'   => 'abftp-requests',
						'status' => $status,
						's'      => $search,
						'paged'  => $i,
					),
					admin_url( 'admin.php' )
				);
				echo $i === $paged ? '<span class="tablenav-pages-navspan button disabled">' . esc_html( $i ) . '</span> ' : '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $i ) . '</a> ';
			}
			echo '</div></div>';
		}
		echo '</div>';
	}

	private static function admin_request_detail( $id ) {
		$request = self::get_request( $id );
		echo '<div class="wrap"><h1>' . esc_html__( 'Request', 'ab-free-theme-plugin' ) . ' #' . esc_html( $id ) . '</h1>';
		self::admin_notice();
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=abftp-requests' ) ) . '">&larr; ' . esc_html__( 'All requests', 'ab-free-theme-plugin' ) . '</a></p>';
		if ( ! $request ) {
			echo '<p>' . esc_html__( 'Request not found.', 'ab-free-theme-plugin' ) . '</p></div>';
			return;
		}
		$file   = self::get_file_for_slug( $request->item_slug );
		$source = 'https://worldpressit.com/downloads/' . $request->item_slug . '/';

		echo '<div class="abftp-card"><h2>' . esc_html( $request->item_name ) . '</h2>';
		echo '<p><span class="abftp-status abftp-status-' . esc_attr( $request->status ) . '">' . esc_html( self::status_label( $request->status ) ) . '</span> &nbsp; ' . esc_html( ucfirst( $request->category ) ) . ' &nbsp;·&nbsp; <a href="' . esc_url( $source ) . '" target="_blank" rel="noopener">' . esc_html__( 'Source listing', 'ab-free-theme-plugin' ) . '</a></p>';
		echo '<table class="form-table"><tbody>';
		$fields = array(
			__( 'Name', 'ab-free-theme-plugin' )     => $request->user_name,
			__( 'Email', 'ab-free-theme-plugin' )    => $request->email,
			__( 'WhatsApp', 'ab-free-theme-plugin' ) => $request->whatsapp ? $request->whatsapp : '-',
			__( 'Message', 'ab-free-theme-plugin' )  => $request->message ? $request->message : '-',
			__( 'Requested (UTC)', 'ab-free-theme-plugin' ) => $request->created_at,
			__( 'Downloads', 'ab-free-theme-plugin' ) => (int) $request->download_count,
			__( 'Link expires (UTC)', 'ab-free-theme-plugin' ) => $request->download_expires ? $request->download_expires : '-',
		);
		foreach ( $fields as $label => $value ) {
			echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		echo '<div class="abftp-card"><h2>' . esc_html__( 'Deliver the file', 'ab-free-theme-plugin' ) . '</h2>';
		if ( $file ) {
			echo '<p>' . sprintf(
				/* translators: 1: file name, 2: file size */
				esc_html__( 'Library already has this file: %1$s (%2$s).', 'ab-free-theme-plugin' ),
				esc_html( $file->original_name ),
				esc_html( size_format( (int) $file->file_size ) )
			) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'abftp_action' );
			echo '<input type="hidden" name="action" value="abftp_action"><input type="hidden" name="do" value="send"><input type="hidden" name="request_id" value="' . esc_attr( $id ) . '">';
			echo '<button class="button button-primary">' . esc_html__( 'Email download link now', 'ab-free-theme-plugin' ) . '</button></form><hr>';
		}
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'abftp_upload' );
		echo '<input type="hidden" name="action" value="abftp_upload"><input type="hidden" name="request_id" value="' . esc_attr( $id ) . '">';
		echo '<p><label><strong>' . esc_html__( 'Upload the ZIP file', 'ab-free-theme-plugin' ) . '</strong><br><input type="file" name="abftp_file" accept=".zip,application/zip" required></label></p>';
		echo '<p class="description">' . esc_html__( 'After upload, the system emails a private download link to this requester and to everyone else waiting for the same item. The file is stored in the library, so future requests for this item are delivered automatically.', 'ab-free-theme-plugin' ) . '</p>';
		echo '<button class="button button-primary">' . esc_html__( 'Upload & send', 'ab-free-theme-plugin' ) . '</button></form></div>';

		// Tracking: everything this person has requested, by email or IP.
		global $wpdb;
		$t      = self::tables();
		$counts = self::person_counts( $request->email, $request->ip, $request->whatsapp );
		$limit  = self::person_limit( $request->email );
		echo '<div class="abftp-card"><h2>' . esc_html__( 'Person tracking', 'ab-free-theme-plugin' ) . '</h2>';
		echo '<p>' . sprintf(
			/* translators: 1: counted requests, 2: limit, 3: email count, 4: IP count, 5: WhatsApp count */
			esc_html__( 'Counted toward the limit: %1$d of %2$d (by email: %3$d, by IP: %4$d, by WhatsApp: %5$d). IP: %6$s', 'ab-free-theme-plugin' ),
			max( $counts ),
			$limit,
			$counts['email'],
			$counts['ip'],
			$counts['whatsapp'],
			esc_html( $request->ip ? $request->ip : '-' )
		) . '</p>';
		$history = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$t['requests']} WHERE email = %s OR (ip <> '' AND ip = %s) ORDER BY id DESC LIMIT 20", $request->email, $request->ip ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Item', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Email', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'IP', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Status', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Downloads', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Date (UTC)', 'ab-free-theme-plugin' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $history as $h ) {
			echo '<tr><td>' . esc_html( $h->item_name ) . '</td><td>' . esc_html( $h->email ) . '</td><td>' . esc_html( $h->ip ) . '</td><td><span class="abftp-status abftp-status-' . esc_attr( $h->status ) . '">' . esc_html( self::status_label( $h->status ) ) . '</span></td><td>' . esc_html( (int) $h->download_count ) . '</td><td>' . esc_html( $h->created_at ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px">';
		wp_nonce_field( 'abftp_action' );
		echo '<input type="hidden" name="action" value="abftp_action"><input type="hidden" name="do" value="allow_extra"><input type="hidden" name="request_id" value="' . esc_attr( $id ) . '">';
		echo '<button class="button">' . esc_html__( 'Allow this person +3 more', 'ab-free-theme-plugin' ) . '</button></form></div>';

		echo '<div class="abftp-card"><h2>' . esc_html__( 'Other actions', 'ab-free-theme-plugin' ) . '</h2>';
		foreach ( array(
			'reject' => __( 'Reject request', 'ab-free-theme-plugin' ),
			'delete' => __( 'Delete request', 'ab-free-theme-plugin' ),
		) as $do => $label ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px" onsubmit="return confirm(\'' . esc_js( __( 'Are you sure?', 'ab-free-theme-plugin' ) ) . '\')">';
			wp_nonce_field( 'abftp_action' );
			echo '<input type="hidden" name="action" value="abftp_action"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="request_id" value="' . esc_attr( $id ) . '">';
			echo '<button class="button">' . esc_html( $label ) . '</button></form>';
		}
		echo '</div></div>';
	}

	public static function admin_library_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$t     = self::tables();
		$files = $wpdb->get_results( "SELECT * FROM {$t['files']} ORDER BY updated_at DESC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		echo '<div class="wrap"><h1>' . esc_html__( 'Free Theme Plugin — File Library', 'ab-free-theme-plugin' ) . '</h1>';
		self::admin_notice();
		echo '<p>' . esc_html__( 'Files you have uploaded. New verified requests for these items are delivered automatically. Upload a file from a request page; uploading again for the same item replaces the old file.', 'ab-free-theme-plugin' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Item', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'File', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Size', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Updated (UTC)', 'ab-free-theme-plugin' ) . '</th><th></th></tr></thead><tbody>';
		if ( ! $files ) {
			echo '<tr><td colspan="5">' . esc_html__( 'Library is empty. Open a request and upload its ZIP — it will appear here.', 'ab-free-theme-plugin' ) . '</td></tr>';
		}
		foreach ( $files as $file ) {
			echo '<tr><td><strong>' . esc_html( $file->item_name ) . '</strong></td><td>' . esc_html( $file->original_name ) . '</td><td>' . esc_html( size_format( (int) $file->file_size ) ) . '</td><td>' . esc_html( $file->updated_at ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" onsubmit="return confirm(\'' . esc_js( __( 'Delete this file from the library?', 'ab-free-theme-plugin' ) ) . '\')">';
			wp_nonce_field( 'abftp_action' );
			echo '<input type="hidden" name="action" value="abftp_action"><input type="hidden" name="do" value="delete_file"><input type="hidden" name="file_id" value="' . esc_attr( $file->id ) . '">';
			echo '<button class="button">' . esc_html__( 'Delete', 'ab-free-theme-plugin' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function admin_tracking_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$t = self::tables();
		$s = self::settings();
		echo '<div class="wrap"><h1>' . esc_html__( 'Free Theme Plugin — Tracking', 'ab-free-theme-plugin' ) . '</h1>';
		self::admin_notice();
		echo '<p>' . sprintf(
			/* translators: %d: max files per person */
			esc_html__( 'Limit: %d free files per person, tracked by email, IP address and WhatsApp number. Verified pending and delivered requests count. Changing only the email does not reset the limit.', 'ab-free-theme-plugin' ),
			max( 1, (int) $s['max_per_person'] )
		) . '</p>';

		$stats = array(
			__( 'Total requests', 'ab-free-theme-plugin' )        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['requests']}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			__( 'Needs file', 'ab-free-theme-plugin' )            => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['requests']} WHERE status = 'pending'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			__( 'Delivered', 'ab-free-theme-plugin' )             => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['requests']} WHERE status = 'fulfilled'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			__( 'Limit reached', 'ab-free-theme-plugin' )         => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['requests']} WHERE status = 'limit_reached'" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			__( 'Files in library', 'ab-free-theme-plugin' )      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['files']}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			__( 'Total downloads', 'ab-free-theme-plugin' )       => (int) $wpdb->get_var( "SELECT COALESCE(SUM(download_count),0) FROM {$t['requests']}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		echo '<div class="abftp-card"><h2>' . esc_html__( 'Overview', 'ab-free-theme-plugin' ) . '</h2><table class="widefat striped"><tbody>';
		foreach ( $stats as $label => $value ) {
			echo '<tr><td>' . esc_html( $label ) . '</td><td><strong>' . esc_html( number_format_i18n( $value ) ) . '</strong></td></tr>';
		}
		echo '</tbody></table></div>';

		$people = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT email, user_name, COUNT(*) AS total, SUM(status = 'fulfilled') AS delivered, MAX(created_at) AS last_at FROM {$t['requests']} WHERE status IN ('pending','fulfilled') GROUP BY email ORDER BY total DESC, last_at DESC LIMIT 30" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		echo '<div class="abftp-card"><h2>' . esc_html__( 'Top requesters (by email)', 'ab-free-theme-plugin' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Email', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Name', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Counted', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Delivered', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Last request (UTC)', 'ab-free-theme-plugin' ) . '</th></tr></thead><tbody>';
		if ( ! $people ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No verified requests yet.', 'ab-free-theme-plugin' ) . '</td></tr>';
		}
		foreach ( (array) $people as $person ) {
			echo '<tr><td>' . esc_html( $person->email ) . '</td><td>' . esc_html( $person->user_name ) . '</td><td><strong>' . esc_html( (int) $person->total ) . ' / ' . esc_html( self::person_limit( $person->email ) ) . '</strong></td><td>' . esc_html( (int) $person->delivered ) . '</td><td>' . esc_html( $person->last_at ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		$ips = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT ip, COUNT(*) AS total, COUNT(DISTINCT email) AS emails, MAX(created_at) AS last_at FROM {$t['requests']} WHERE ip <> '' AND status IN ('pending','fulfilled') GROUP BY ip ORDER BY total DESC, last_at DESC LIMIT 30" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		echo '<div class="abftp-card"><h2>' . esc_html__( 'Top IP addresses', 'ab-free-theme-plugin' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'An IP with several different emails is a misuse signal — the limit still applies by IP.', 'ab-free-theme-plugin' ) . '</p>';
		echo '<table class="widefat striped"><thead><tr><th>IP</th><th>' . esc_html__( 'Counted', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Different emails', 'ab-free-theme-plugin' ) . '</th><th>' . esc_html__( 'Last request (UTC)', 'ab-free-theme-plugin' ) . '</th></tr></thead><tbody>';
		if ( ! $ips ) {
			echo '<tr><td colspan="4">' . esc_html__( 'No verified requests yet.', 'ab-free-theme-plugin' ) . '</td></tr>';
		}
		foreach ( (array) $ips as $row ) {
			echo '<tr><td>' . esc_html( $row->ip ) . '</td><td><strong>' . esc_html( (int) $row->total ) . '</strong></td><td>' . esc_html( (int) $row->emails ) . '</td><td>' . esc_html( $row->last_at ) . '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	public static function register_settings() {
		register_setting(
			'abftp_settings_group',
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);
	}

	public static function sanitize_settings( $input ) {
		$current = self::settings();
		return array(
			'notify_email'  => isset( $input['notify_email'] ) && is_email( $input['notify_email'] ) ? sanitize_email( $input['notify_email'] ) : $current['notify_email'],
			'expiry_days'   => isset( $input['expiry_days'] ) ? max( 1, min( 90, absint( $input['expiry_days'] ) ) ) : $current['expiry_days'],
			'max_downloads' => isset( $input['max_downloads'] ) ? max( 1, min( 100, absint( $input['max_downloads'] ) ) ) : $current['max_downloads'],
			'auto_deliver'  => empty( $input['auto_deliver'] ) ? 0 : 1,
			'max_per_person' => isset( $input['max_per_person'] ) ? max( 1, min( 100, absint( $input['max_per_person'] ) ) ) : $current['max_per_person'],
			'page_slug'     => isset( $input['page_slug'] ) ? sanitize_title( $input['page_slug'] ) : $current['page_slug'],
		);
	}

	public static function admin_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = self::settings();
		echo '<div class="wrap"><h1>' . esc_html__( 'Free Theme Plugin — Settings', 'ab-free-theme-plugin' ) . '</h1>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'abftp_settings_group' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="abftp-notify">' . esc_html__( 'Notify email (new requests)', 'ab-free-theme-plugin' ) . '</label></th><td><input id="abftp-notify" type="email" class="regular-text" name="' . esc_attr( self::OPTION ) . '[notify_email]" value="' . esc_attr( $s['notify_email'] ) . '"></td></tr>';
		echo '<tr><th><label for="abftp-expiry">' . esc_html__( 'Download link expiry (days)', 'ab-free-theme-plugin' ) . '</label></th><td><input id="abftp-expiry" type="number" min="1" max="90" name="' . esc_attr( self::OPTION ) . '[expiry_days]" value="' . esc_attr( $s['expiry_days'] ) . '"></td></tr>';
		echo '<tr><th><label for="abftp-maxdl">' . esc_html__( 'Max downloads per link', 'ab-free-theme-plugin' ) . '</label></th><td><input id="abftp-maxdl" type="number" min="1" max="100" name="' . esc_attr( self::OPTION ) . '[max_downloads]" value="' . esc_attr( $s['max_downloads'] ) . '"></td></tr>';
		echo '<tr><th>' . esc_html__( 'Auto-deliver from library', 'ab-free-theme-plugin' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( self::OPTION ) . '[auto_deliver]" value="1" ' . checked( 1, (int) $s['auto_deliver'], false ) . '> ' . esc_html__( 'If the file is already in the library, email the download link immediately after email confirmation.', 'ab-free-theme-plugin' ) . '</label></td></tr>';
		echo '<tr><th><label for="abftp-maxperson">' . esc_html__( 'Max free files per person', 'ab-free-theme-plugin' ) . '</label></th><td><input id="abftp-maxperson" type="number" min="1" max="100" name="' . esc_attr( self::OPTION ) . '[max_per_person]" value="' . esc_attr( $s['max_per_person'] ) . '"><p class="description">' . esc_html__( 'Tracked by email, IP address and WhatsApp number. Verified pending + delivered requests count toward the limit.', 'ab-free-theme-plugin' ) . '</p></td></tr>';
		echo '<tr><th><label for="abftp-slug">' . esc_html__( 'Search page slug', 'ab-free-theme-plugin' ) . '</label></th><td><input id="abftp-slug" type="text" class="regular-text" name="' . esc_attr( self::OPTION ) . '[page_slug]" value="' . esc_attr( $s['page_slug'] ) . '"><p class="description">' . esc_html__( 'Slug of the page containing the [ab_free_theme_plugin] shortcode. Confirmation links redirect there.', 'ab-free-theme-plugin' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button();
		echo '</form></div>';
	}

	/* ------------------------------------------------------- import/export */

	private static function export_data() {
		global $wpdb;
		$t        = self::tables();
		$requests = $wpdb->get_results( "SELECT * FROM {$t['requests']} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$files    = $wpdb->get_results( "SELECT * FROM {$t['files']} ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $files as &$file ) {
			$file['archive_path'] = 'files/' . $file['item_slug'] . '.zip';
			unset( $file['file_path'] );
		}
		unset( $file );
		return array(
			'plugin'         => 'ab-free-theme-plugin',
			'format_version' => 1,
			'plugin_version' => ABFTP_VERSION,
			'exported_at'    => gmdate( 'c' ),
			'site_url'       => home_url( '/' ),
			'settings'       => self::settings(),
			'allowances'     => (array) get_option( 'abftp_allowances', array() ),
			'requests'       => $requests,
			'files'          => $files,
		);
	}

	public static function admin_import_export_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$t             = self::tables();
		$request_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['requests']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$file_count    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['files']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$people_count  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT email) FROM {$t['requests']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		echo '<div class="wrap"><h1>' . esc_html__( 'Free Theme Plugin — Import / Export', 'ab-free-theme-plugin' ) . '</h1>';
		self::admin_notice();
		echo '<p>' . sprintf(
			/* translators: 1: requests, 2: people, 3: library files */
			esc_html__( 'Current data: %1$d requests from %2$d people, %3$d files in the library.', 'ab-free-theme-plugin' ),
			$request_count,
			$people_count,
			$file_count
		) . '</p>';

		echo '<div class="abftp-card"><h2>' . esc_html__( 'Export all user data', 'ab-free-theme-plugin' ) . '</h2>';
		echo '<p>' . esc_html__( 'Exports contain personal data (names, emails, WhatsApp numbers, IP addresses) and private download-token hashes. Keep export files private — never publish or share them publicly.', 'ab-free-theme-plugin' ) . '</p>';
		$exports = array(
			'zip'  => array( __( 'Full backup ZIP (recommended)', 'ab-free-theme-plugin' ), __( 'All requests, tracking allowances, settings and the actual library ZIP files. Use this to move or restore the whole system.', 'ab-free-theme-plugin' ) ),
			'json' => array( __( 'Data JSON', 'ab-free-theme-plugin' ), __( 'All requests, allowances and settings, plus library file details — without the ZIP files themselves.', 'ab-free-theme-plugin' ) ),
			'csv'  => array( __( 'Requests CSV', 'ab-free-theme-plugin' ), __( 'All requester/user data in a spreadsheet-friendly CSV (no token hashes).', 'ab-free-theme-plugin' ) ),
		);
		foreach ( $exports as $type => $info ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 14px">';
			wp_nonce_field( 'abftp_export' );
			echo '<input type="hidden" name="action" value="abftp_export"><input type="hidden" name="export_type" value="' . esc_attr( $type ) . '">';
			echo '<button class="button ' . ( 'zip' === $type ? 'button-primary' : '' ) . '">' . esc_html( $info[0] ) . '</button> ';
			echo '<span class="description">' . esc_html( $info[1] ) . '</span></form>';
		}
		echo '</div>';

		echo '<div class="abftp-card"><h2>' . esc_html__( 'Import user data', 'ab-free-theme-plugin' ) . '</h2>';
		echo '<p>' . esc_html__( 'Import a full backup ZIP, a data JSON, or a requests CSV exported by this plugin.', 'ab-free-theme-plugin' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'abftp_import' );
		echo '<input type="hidden" name="action" value="abftp_import">';
		echo '<p><label><strong>' . esc_html__( 'Import file (.zip, .json or .csv)', 'ab-free-theme-plugin' ) . '</strong><br><input type="file" name="abftp_import_file" accept=".zip,.json,.csv" required></label></p>';
		echo '<p><label><input type="radio" name="import_mode" value="merge" checked> <strong>' . esc_html__( 'Merge (safe)', 'ab-free-theme-plugin' ) . '</strong> — ' . esc_html__( 'add new records, skip duplicates and library files that already exist. Nothing is deleted.', 'ab-free-theme-plugin' ) . '</label><br>';
		echo '<label><input type="radio" name="import_mode" value="replace"> <strong>' . esc_html__( 'Replace all', 'ab-free-theme-plugin' ) . '</strong> — ' . esc_html__( 'delete ALL current requests and library files first, then import. Use only for a full restore.', 'ab-free-theme-plugin' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="include_settings" value="1"> ' . esc_html__( 'Also import settings and per-person allowances (JSON/ZIP only)', 'ab-free-theme-plugin' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="confirm_replace" value="1"> ' . esc_html__( 'I understand Replace all deletes current user data (required only for Replace all)', 'ab-free-theme-plugin' ) . '</label></p>';
		echo '<button class="button button-primary">' . esc_html__( 'Import', 'ab-free-theme-plugin' ) . '</button>';
		echo '</form></div></div>';
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'abftp_export' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'ab-free-theme-plugin' ) );
		}
		$type  = isset( $_POST['export_type'] ) ? sanitize_key( wp_unslash( $_POST['export_type'] ) ) : 'zip';
		$stamp = gmdate( 'Ymd-His' );
		$data  = self::export_data();

		if ( 'csv' === $type ) {
			$columns = array( 'id', 'item_slug', 'item_name', 'category', 'user_name', 'email', 'whatsapp', 'message', 'status', 'download_count', 'download_expires', 'file_id', 'ip', 'user_agent', 'created_at', 'verified_at', 'fulfilled_at' );
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="ab-free-theme-plugin-requests-' . $stamp . '.csv"' );
			$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fputcsv( $out, $columns );
			foreach ( $data['requests'] as $row ) {
				$line = array();
				foreach ( $columns as $col ) {
					$value = isset( $row[ $col ] ) ? (string) $row[ $col ] : '';
					if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) ) {
						$value = "'" . $value; // Spreadsheet formula-injection guard.
					}
					$line[] = $value;
				}
				fputcsv( $out, $line );
			}
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit;
		}

		if ( 'json' === $type ) {
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="ab-free-theme-plugin-backup-' . $stamp . '.json"' );
			echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;
		}

		// Full backup ZIP: backup.json + library files.
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( esc_html__( 'ZipArchive is not available on this server. Use the JSON export instead.', 'ab-free-theme-plugin' ) );
		}
		global $wpdb;
		$t         = self::tables();
		$file_rows = $wpdb->get_results( "SELECT * FROM {$t['files']} ORDER BY id ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$tmp       = self::private_dir() . '/export-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		$zip       = new ZipArchive();
		if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			wp_die( esc_html__( 'Could not create the export ZIP.', 'ab-free-theme-plugin' ) );
		}
		$zip->addFromString( 'backup.json', wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		foreach ( (array) $file_rows as $file ) {
			if ( file_exists( $file->file_path ) ) {
				$zip->addFile( $file->file_path, 'files/' . $file->item_slug . '.zip' );
			}
		}
		$zip->close();
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="ab-free-theme-plugin-full-backup-' . $stamp . '.zip"' );
		header( 'Content-Length: ' . filesize( $tmp ) );
		readfile( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	private static function import_redirect( $msg, $counts = array() ) {
		$args = array(
			'page'      => 'abftp-import-export',
			'abftp_msg' => $msg,
		);
		foreach ( $counts as $key => $value ) {
			$args[ $key ] = (int) $value;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_import() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'abftp_import' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'ab-free-theme-plugin' ) );
		}
		$mode             = isset( $_POST['import_mode'] ) && 'replace' === $_POST['import_mode'] ? 'replace' : 'merge'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$include_settings = ! empty( $_POST['include_settings'] );
		if ( 'replace' === $mode && empty( $_POST['confirm_replace'] ) ) {
			self::import_redirect( 'import_confirm' );
		}
		if ( empty( $_FILES['abftp_import_file'] ) || UPLOAD_ERR_OK !== (int) $_FILES['abftp_import_file']['error'] ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::import_redirect( 'no_file' );
		}
		$original = sanitize_file_name( wp_unslash( $_FILES['abftp_import_file']['name'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$tmp      = isset( $_FILES['abftp_import_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['abftp_import_file']['tmp_name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$ext      = strtolower( pathinfo( $original, PATHINFO_EXTENSION ) );
		if ( ! is_uploaded_file( $tmp ) || ! in_array( $ext, array( 'zip', 'json', 'csv' ), true ) ) {
			self::import_redirect( 'import_bad_file' );
		}

		$data        = null;
		$zip_entries = array();
		if ( 'json' === $ext ) {
			$data = json_decode( (string) file_get_contents( $tmp ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		} elseif ( 'csv' === $ext ) {
			$data = self::parse_requests_csv( $tmp );
		} else {
			if ( ! class_exists( 'ZipArchive' ) ) {
				self::import_redirect( 'import_bad_file' );
			}
			$zip = new ZipArchive();
			if ( true !== $zip->open( $tmp ) ) {
				self::import_redirect( 'import_bad_file' );
			}
			$json = $zip->getFromName( 'backup.json' );
			$data = $json ? json_decode( $json, true ) : null;
			if ( is_array( $data ) && ! empty( $data['files'] ) ) {
				foreach ( $data['files'] as $file ) {
					if ( ! empty( $file['archive_path'] ) ) {
						$content = $zip->getFromName( $file['archive_path'] );
						if ( false !== $content ) {
							$zip_entries[ $file['archive_path'] ] = $content;
						}
					}
				}
			}
			$zip->close();
		}

		if ( ! is_array( $data ) || ( isset( $data['plugin'] ) && 'ab-free-theme-plugin' !== $data['plugin'] ) || ! isset( $data['requests'] ) || ! is_array( $data['requests'] ) ) {
			self::import_redirect( 'import_bad_file' );
		}

		global $wpdb;
		$t = self::tables();

		if ( 'replace' === $mode ) {
			$old_files = $wpdb->get_results( "SELECT file_path FROM {$t['files']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $old_files as $old ) {
				if ( $old->file_path && file_exists( $old->file_path ) ) {
					unlink( $old->file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
			}
			$wpdb->query( "DELETE FROM {$t['requests']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$t['files']}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		// Library files first, so requests can be remapped to them.
		$file_id_map   = array();
		$imported_files = 0;
		$skipped        = 0;
		$dir            = self::private_dir();
		foreach ( (array) ( isset( $data['files'] ) ? $data['files'] : array() ) as $file ) {
			$slug = isset( $file['item_slug'] ) ? sanitize_title( $file['item_slug'] ) : '';
			if ( ! $slug ) {
				$skipped++;
				continue;
			}
			$existing = self::get_file_for_slug( $slug );
			if ( $existing && 'merge' === $mode ) {
				if ( isset( $file['id'] ) ) {
					$file_id_map[ (int) $file['id'] ] = (int) $existing->id;
				}
				$skipped++;
				continue;
			}
			$archive_path = isset( $file['archive_path'] ) ? $file['archive_path'] : 'files/' . $slug . '.zip';
			if ( ! isset( $zip_entries[ $archive_path ] ) || 'PK' !== substr( $zip_entries[ $archive_path ], 0, 2 ) ) {
				$skipped++; // Metadata-only import (JSON/CSV): no file content to restore.
				continue;
			}
			$stored = $dir . '/' . $slug . '-' . bin2hex( random_bytes( 8 ) ) . '.zip';
			if ( false === file_put_contents( $stored, $zip_entries[ $archive_path ] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
				$skipped++;
				continue;
			}
			chmod( $stored, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$row = array(
				'item_slug'     => $slug,
				'item_name'     => isset( $file['item_name'] ) ? sanitize_text_field( $file['item_name'] ) : $slug,
				'file_path'     => $stored,
				'original_name' => isset( $file['original_name'] ) ? sanitize_file_name( $file['original_name'] ) : $slug . '.zip',
				'file_size'     => (int) filesize( $stored ),
				'uploaded_by'   => get_current_user_id(),
				'created_at'    => self::sanitize_datetime( isset( $file['created_at'] ) ? $file['created_at'] : '' ),
				'updated_at'    => self::sanitize_datetime( isset( $file['updated_at'] ) ? $file['updated_at'] : '' ),
			);
			if ( 'replace' === $mode && ! empty( $file['id'] ) ) {
				$row['id'] = (int) $file['id'];
			}
			$wpdb->insert( $t['files'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->insert_id ) {
				if ( isset( $file['id'] ) ) {
					$file_id_map[ (int) $file['id'] ] = (int) $wpdb->insert_id;
				}
				$imported_files++;
			} else {
				unlink( $stored ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				$skipped++;
			}
		}

		$imported_requests = 0;
		$statuses          = array( 'pending_verification', 'pending', 'fulfilled', 'rejected', 'expired', 'limit_reached' );
		foreach ( $data['requests'] as $request ) {
			$email = isset( $request['email'] ) ? sanitize_email( $request['email'] ) : '';
			$slug  = isset( $request['item_slug'] ) ? sanitize_title( $request['item_slug'] ) : '';
			$name  = isset( $request['user_name'] ) ? sanitize_text_field( $request['user_name'] ) : '';
			if ( ! is_email( $email ) || ! $slug || '' === $name ) {
				$skipped++;
				continue;
			}
			$created = self::sanitize_datetime( isset( $request['created_at'] ) ? $request['created_at'] : '' );
			if ( 'merge' === $mode ) {
				$dupe = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t['requests']} WHERE email = %s AND item_slug = %s AND created_at = %s LIMIT 1", $email, $slug, $created ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $dupe ) {
					$skipped++;
					continue;
				}
			}
			$status  = isset( $request['status'] ) && in_array( $request['status'], $statuses, true ) ? $request['status'] : 'pending';
			$file_id = 0;
			if ( ! empty( $request['file_id'] ) && isset( $file_id_map[ (int) $request['file_id'] ] ) ) {
				$file_id = $file_id_map[ (int) $request['file_id'] ];
			} else {
				$library = self::get_file_for_slug( $slug );
				$file_id = $library ? (int) $library->id : 0;
			}
			if ( 'fulfilled' === $status && ! $file_id ) {
				$status = ! empty( $request['verified_at'] ) ? 'pending' : 'pending_verification';
			}
			$row = array(
				'item_slug'           => $slug,
				'item_name'           => isset( $request['item_name'] ) ? sanitize_text_field( $request['item_name'] ) : $slug,
				'category'            => isset( $request['category'] ) ? sanitize_text_field( $request['category'] ) : 'plugin',
				'user_name'           => $name,
				'email'               => $email,
				'whatsapp'            => isset( $request['whatsapp'] ) ? sanitize_text_field( $request['whatsapp'] ) : '',
				'message'             => isset( $request['message'] ) ? sanitize_textarea_field( $request['message'] ) : '',
				'status'              => $status,
				'verify_token_hash'   => isset( $request['verify_token_hash'] ) && preg_match( '/^[a-f0-9]{64}$/', $request['verify_token_hash'] ) ? $request['verify_token_hash'] : '',
				'verify_expires'      => self::sanitize_datetime( isset( $request['verify_expires'] ) ? $request['verify_expires'] : '', true ),
				'download_token_hash' => isset( $request['download_token_hash'] ) && preg_match( '/^[a-f0-9]{64}$/', $request['download_token_hash'] ) ? $request['download_token_hash'] : '',
				'download_expires'    => self::sanitize_datetime( isset( $request['download_expires'] ) ? $request['download_expires'] : '', true ),
				'download_count'      => isset( $request['download_count'] ) ? absint( $request['download_count'] ) : 0,
				'file_id'             => $file_id,
				'ip'                  => isset( $request['ip'] ) ? substr( sanitize_text_field( $request['ip'] ), 0, 64 ) : '',
				'user_agent'          => isset( $request['user_agent'] ) ? substr( sanitize_text_field( $request['user_agent'] ), 0, 500 ) : '',
				'created_at'          => $created,
				'verified_at'         => self::sanitize_datetime( isset( $request['verified_at'] ) ? $request['verified_at'] : '', true ),
				'fulfilled_at'        => self::sanitize_datetime( isset( $request['fulfilled_at'] ) ? $request['fulfilled_at'] : '', true ),
			);
			if ( 'replace' === $mode && ! empty( $request['id'] ) ) {
				$row['id'] = (int) $request['id'];
			}
			$wpdb->insert( $t['requests'], $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->insert_id ) {
				$imported_requests++;
			} else {
				$skipped++;
			}
		}

		if ( $include_settings ) {
			if ( ! empty( $data['settings'] ) && is_array( $data['settings'] ) ) {
				update_option( self::OPTION, self::sanitize_settings( $data['settings'] ) );
			}
			if ( isset( $data['allowances'] ) && is_array( $data['allowances'] ) ) {
				$allowances = 'replace' === $mode ? array() : (array) get_option( 'abftp_allowances', array() );
				foreach ( $data['allowances'] as $email => $extra ) {
					if ( is_email( $email ) ) {
						$allowances[ strtolower( $email ) ] = absint( $extra );
					}
				}
				update_option( 'abftp_allowances', $allowances );
			}
		}

		self::import_redirect(
			'imported',
			array(
				'imp_r' => $imported_requests,
				'imp_f' => $imported_files,
				'imp_s' => $skipped,
			)
		);
	}

	private static function sanitize_datetime( $value, $nullable = false ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
			return $nullable ? null : current_time( 'mysql', true );
		}
		$time = strtotime( $value );
		return $time ? gmdate( 'Y-m-d H:i:s', $time ) : ( $nullable ? null : current_time( 'mysql', true ) );
	}

	private static function parse_requests_csv( $path ) {
		$handle = fopen( $path, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return null;
		}
		$header = fgetcsv( $handle );
		if ( ! $header ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return null;
		}
		$header   = array_map( 'trim', $header );
		$requests = array();
		while ( false !== ( $line = fgetcsv( $handle ) ) ) {
			if ( count( $line ) === count( $header ) ) {
				$requests[] = array_combine( $header, $line );
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array(
			'plugin'   => 'ab-free-theme-plugin',
			'requests' => $requests,
			'files'    => array(),
		);
	}

	/* --------------------------------------------------------- admin actions */

	private static function admin_redirect( $msg, $request_id = 0 ) {
		$args = array(
			'page'      => 'abftp-requests',
			'abftp_msg' => $msg,
		);
		if ( $request_id ) {
			$args['request'] = $request_id;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_upload() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'abftp_upload' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'ab-free-theme-plugin' ) );
		}
		$request_id = isset( $_POST['request_id'] ) ? absint( $_POST['request_id'] ) : 0;
		$request    = $request_id ? self::get_request( $request_id ) : null;
		if ( ! $request ) {
			self::admin_redirect( 'error' );
		}
		if ( empty( $_FILES['abftp_file'] ) || ! isset( $_FILES['abftp_file']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['abftp_file']['error'] ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::admin_redirect( 'no_file', $request_id );
		}
		$original = sanitize_file_name( wp_unslash( $_FILES['abftp_file']['name'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$tmp      = isset( $_FILES['abftp_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['abftp_file']['tmp_name'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( 'zip' !== strtolower( pathinfo( $original, PATHINFO_EXTENSION ) ) || ! is_uploaded_file( $tmp ) ) {
			self::admin_redirect( 'not_zip', $request_id );
		}
		// Confirm it really is a readable ZIP when the extension is available.
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true !== $zip->open( $tmp ) ) {
				self::admin_redirect( 'not_zip', $request_id );
			}
			$zip->close();
		}

		$dir       = self::private_dir();
		$stored    = $dir . '/' . $request->item_slug . '-' . bin2hex( random_bytes( 8 ) ) . '.zip';
		if ( ! move_uploaded_file( $tmp, $stored ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			self::admin_redirect( 'error', $request_id );
		}
		chmod( $stored, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		global $wpdb;
		$t        = self::tables();
		$existing = self::get_file_for_slug( $request->item_slug );
		$now      = current_time( 'mysql', true );
		$data     = array(
			'item_slug'     => $request->item_slug,
			'item_name'     => $request->item_name,
			'file_path'     => $stored,
			'original_name' => $original,
			'file_size'     => (int) filesize( $stored ),
			'uploaded_by'   => get_current_user_id(),
			'updated_at'    => $now,
		);
		if ( $existing ) {
			if ( $existing->file_path !== $stored && file_exists( $existing->file_path ) ) {
				unlink( $existing->file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			$wpdb->update( $t['files'], $data, array( 'id' => (int) $existing->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$file_id = (int) $existing->id;
		} else {
			$data['created_at'] = $now;
			$wpdb->insert( $t['files'], $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$file_id = (int) $wpdb->insert_id;
		}
		$file = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['files']} WHERE id = %d", $file_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Deliver to this requester plus everyone else verified and waiting.
		$waiting = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$t['requests']} WHERE item_slug = %s AND status IN ('pending','fulfilled') AND verified_at IS NOT NULL", $request->item_slug ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$delivered_ids = array();
		foreach ( (array) $waiting as $waiting_request ) {
			// Only re-send to already-fulfilled rows when this is the opened request.
			if ( 'fulfilled' === $waiting_request->status && (int) $waiting_request->id !== $request_id ) {
				continue;
			}
			self::fulfill( $waiting_request, $file );
			$delivered_ids[] = (int) $waiting_request->id;
		}
		if ( ! in_array( $request_id, $delivered_ids, true ) && $request->verified_at ) {
			self::fulfill( $request, $file );
		}
		self::admin_redirect( 'uploaded', $request_id );
	}

	public static function handle_admin_action() {
		if ( ! current_user_can( 'manage_options' ) || ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'abftp_action' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'ab-free-theme-plugin' ) );
		}
		global $wpdb;
		$t          = self::tables();
		$do         = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$request_id = isset( $_POST['request_id'] ) ? absint( $_POST['request_id'] ) : 0;

		if ( 'delete_file' === $do ) {
			$file_id = isset( $_POST['file_id'] ) ? absint( $_POST['file_id'] ) : 0;
			$file    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t['files']} WHERE id = %d", $file_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $file ) {
				if ( file_exists( $file->file_path ) ) {
					unlink( $file->file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
				$wpdb->delete( $t['files'], array( 'id' => $file_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			wp_safe_redirect( add_query_arg(
				array(
					'page'      => 'abftp-library',
					'abftp_msg' => 'deleted',
				),
				admin_url( 'admin.php' )
			) );
			exit;
		}

		$request = $request_id ? self::get_request( $request_id ) : null;
		if ( ! $request ) {
			self::admin_redirect( 'error' );
		}
		if ( 'allow_extra' === $do ) {
			$allowances = (array) get_option( 'abftp_allowances', array() );
			$key        = strtolower( $request->email );
			$allowances[ $key ] = ( isset( $allowances[ $key ] ) ? (int) $allowances[ $key ] : 0 ) + 3;
			update_option( 'abftp_allowances', $allowances );
			if ( 'limit_reached' === $request->status ) {
				$wpdb->update( $t['requests'], array( 'status' => 'pending', 'verified_at' => current_time( 'mysql', true ) ), array( 'id' => $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::notify_admin( self::get_request( $request_id ) );
			}
			self::admin_redirect( 'sent', $request_id );
		}
		if ( 'send' === $do ) {
			$file = self::get_file_for_slug( $request->item_slug );
			if ( ! $file || ! file_exists( $file->file_path ) ) {
				self::admin_redirect( 'error', $request_id );
			}
			self::fulfill( $request, $file );
			self::admin_redirect( 'sent', $request_id );
		}
		if ( 'reject' === $do ) {
			$wpdb->update( $t['requests'], array( 'status' => 'rejected' ), array( 'id' => $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::admin_redirect( 'rejected', $request_id );
		}
		if ( 'delete' === $do ) {
			$wpdb->delete( $t['requests'], array( 'id' => $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::admin_redirect( 'deleted' );
		}
		self::admin_redirect( 'error', $request_id );
	}
}

register_activation_hook( __FILE__, array( 'AB_Free_Theme_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AB_Free_Theme_Plugin', 'deactivate' ) );
AB_Free_Theme_Plugin::init();
