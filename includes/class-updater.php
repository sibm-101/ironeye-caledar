<?php
/**
 * Updates from GitHub Releases.
 *
 * Publishing a GitHub release (tag vX.Y.Z with an "ironeye-booking.zip" asset,
 * which the included GitHub Action builds automatically) makes the update show
 * up in Dashboard > Updates and on the Plugins screen, like any other plugin.
 * Works with private repositories when a read-only access token is saved.
 *
 * @package IroneyeBooking
 */

defined( 'ABSPATH' ) || exit;

/**
 * GitHub updater.
 */
class IEB_Updater {

	const OPT_REPO  = 'ieb_update_repo';
	const OPT_TOKEN = 'ieb_update_token'; // Encrypted.
	const CACHE     = 'ieb_update_release';
	const ASSET     = 'ironeye-booking.zip';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( __CLASS__, 'download' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ) );
	}

	/**
	 * Repo "owner/name".
	 *
	 * @return string
	 */
	public static function repo() {
		$repo = trim( (string) get_option( self::OPT_REPO, IEB_DEFAULT_REPO ) );
		return preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ? $repo : IEB_DEFAULT_REPO;
	}

	/**
	 * Headers for GitHub API.
	 *
	 * @param string $accept Accept header.
	 * @return array
	 */
	private static function headers( $accept = 'application/vnd.github+json' ) {
		$h     = array(
			'Accept'     => $accept,
			'User-Agent' => 'Ironeye-Booking-Updater',
		);
		$token = IEB_Crypto::get_option( self::OPT_TOKEN );
		if ( $token ) {
			$h['Authorization'] = 'Bearer ' . $token;
		}
		return $h;
	}

	/**
	 * Latest release (cached 6 hours).
	 *
	 * @param bool $force Bypass cache.
	 * @return array|WP_Error
	 */
	public static function latest( $force = false ) {
		$cached = get_transient( self::CACHE );
		if ( ! $force && is_array( $cached ) ) {
			return $cached;
		}
		$res = wp_remote_get(
			'https://api.github.com/repos/' . self::repo() . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => self::headers(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			$msg = 404 === $code ? 'No release found (or the repository is private and no valid token is saved).' : 'GitHub returned HTTP ' . $code;
			set_transient( self::CACHE, array( 'error' => $msg ), HOUR_IN_SECONDS );
			return new WP_Error( 'ieb_update', $msg );
		}
		$asset = null;
		foreach ( $body['assets'] ?? array() as $a ) {
			if ( self::ASSET === $a['name'] ) {
				$asset = $a;
				break;
			}
		}
		$release = array(
			'version'   => ltrim( (string) $body['tag_name'], 'vV' ),
			'url'       => $body['html_url'] ?? '',
			'notes'     => (string) ( $body['body'] ?? '' ),
			'published' => $body['published_at'] ?? '',
			// API URL of the asset; downloaded by self::download() so private repos work too.
			'package'   => $asset ? $asset['url'] : '',
		);
		set_transient( self::CACHE, $release, 6 * HOUR_IN_SECONDS );
		return $release;
	}

	/**
	 * Core update check for plugins with "Update URI: https://github.com/...".
	 *
	 * @param array|false $update      Update data.
	 * @param array       $plugin_data Plugin headers.
	 * @param string      $plugin_file Plugin file.
	 * @return array|false
	 */
	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( IEB_FILE ) !== $plugin_file ) {
			return $update;
		}
		$release = self::latest();
		if ( is_wp_error( $release ) || empty( $release['version'] ) || empty( $release['package'] ) ) {
			return $update;
		}
		return array(
			'id'           => 'github.com/' . self::repo(),
			'slug'         => dirname( plugin_basename( IEB_FILE ) ),
			'version'      => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires_php' => '7.4',
		);
	}

	/**
	 * "View details" popup.
	 *
	 * @param mixed  $result Result.
	 * @param string $action Action.
	 * @param object $args   Args.
	 * @return mixed
	 */
	public static function info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( plugin_basename( IEB_FILE ) ) !== $args->slug ) {
			return $result;
		}
		$release = self::latest();
		if ( is_wp_error( $release ) || empty( $release['version'] ) ) {
			return $result;
		}
		return (object) array(
			'name'          => 'Ironeye Booking',
			'slug'          => $args->slug,
			'version'       => $release['version'],
			'author'        => 'Ironeye',
			'homepage'      => 'https://github.com/' . self::repo(),
			'requires'      => '6.0',
			'requires_php'  => '7.4',
			'last_updated'  => $release['published'],
			'download_link' => $release['package'],
			'sections'      => array(
				'changelog' => wpautop( esc_html( $release['notes'] ? $release['notes'] : 'See the release on GitHub.' ) ),
			),
		);
	}

	/**
	 * Download the release asset (handles private repos and GitHub's redirect to storage).
	 *
	 * @param bool|string|WP_Error $reply   Reply.
	 * @param string               $package Package URL.
	 * @return bool|string|WP_Error
	 */
	public static function download( $reply, $package ) {
		$prefix = 'https://api.github.com/repos/' . self::repo() . '/releases/assets/';
		if ( 0 !== strpos( (string) $package, $prefix ) ) {
			return $reply;
		}
		// Step 1: ask GitHub for the asset; it answers with a short-lived signed URL.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$res = wp_remote_get(
			$package,
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => self::headers( 'application/octet-stream' ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code     = wp_remote_retrieve_response_code( $res );
		$location = wp_remote_retrieve_header( $res, 'location' );
		if ( $code >= 300 && $code < 400 && $location ) {
			// Step 2: download from storage WITHOUT the GitHub token.
			return download_url( $location, 300 );
		}
		if ( 200 === $code ) {
			$tmp = wp_tempnam( self::ASSET );
			file_put_contents( $tmp, wp_remote_retrieve_body( $res ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $tmp;
		}
		return new WP_Error( 'ieb_update_download', 'Could not download the update from GitHub (HTTP ' . $code . '). Check the access token in Ironeye Booking > Settings.' );
	}

	/**
	 * Make sure the unzipped folder keeps the installed folder name.
	 *
	 * @param string      $source        Source dir.
	 * @param string      $remote_source Remote dir.
	 * @param WP_Upgrader $upgrader      Upgrader.
	 * @param array       $hook_extra    Extra.
	 * @return string|WP_Error
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || plugin_basename( IEB_FILE ) !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . dirname( plugin_basename( IEB_FILE ) ) . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return $source;
	}

	/**
	 * Clear cache after updating.
	 */
	public static function flush() {
		delete_transient( self::CACHE );
	}
}
