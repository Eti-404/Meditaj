<?php
/**
 * Plugin Name: EG Care - Doctor Calling & Appointment System
 * Plugin URI:  https://github.com/kamrulhasan2/Meditaj
 * Description: Telemedicine and doctor appointment booking platform with Agora video integration and local payment options.
 * Version:     1.5.0
 * Author:      Kamrul Hasan
 * Text Domain: eg-care
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * @package EGCare
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define constants.
define( 'EG_CARE_VERSION', '1.5.0' );
define( 'EG_CARE_PATH', plugin_dir_path( __FILE__ ) );
define( 'EG_CARE_URL', plugin_dir_url( __FILE__ ) );

/**
 * Version string for a plugin asset.
 *
 * Returns the file's modification time, so browsers, page caches and CSS/JS
 * combining can hold on to a file for as long as it does not change - and drop
 * it the moment it does.
 *
 * The plugin version alone was not enough: a release where the version bump
 * lands before the changed asset leaves every browser that loaded the site in
 * between holding a stale file under a URL that will never change again. The
 * mtime moves with the file itself, so that window cannot happen. It costs one
 * stat() per asset, which the OS has cached anyway. EG_CARE_VERSION remains the
 * fallback when the file cannot be found.
 *
 * @param string $relative_path Path relative to the plugin root, e.g. 'assets/js/booking.js'.
 * @return string Version string.
 */
function eg_care_asset_version( $relative_path ) {
	static $cache = array();

	if ( isset( $cache[ $relative_path ] ) ) {
		return $cache[ $relative_path ];
	}

	$file    = EG_CARE_PATH . ltrim( $relative_path, '/' );
	$version = EG_CARE_VERSION;

	if ( file_exists( $file ) ) {
		$mtime = filemtime( $file );
		if ( $mtime ) {
			$version = EG_CARE_VERSION . '.' . $mtime;
		}
	}

	$cache[ $relative_path ] = $version;

	return $version;
}

/**
 * Register Autoloader for EG Care Namespaced Classes.
 * Maps e.g. \EGCare\DB to includes/class-db.php.
 */
spl_autoload_register(
	function ( $class ) {
		$prefix   = 'EGCare\\';
		$base_dir = EG_CARE_PATH . 'includes/';

		$len = strlen( $prefix );
		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
			return;
		}

		$relative_class = substr( $class, $len );

		// Convert PascalCase / camelCase to wordpress lowercase hyphenated filename.
		// e.g. RestControllerDoctors -> class-rest-controller-doctors.php
		$filename = 'class-' . strtolower( preg_replace( '/([a-z])([A-Z])/', '$1-$2', $relative_class ) ) . '.php';

		$file = $base_dir . $filename;

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

// Schema changes are handled by DB::create_tables(), which the version check
// further down runs only when DB_VERSION moves. There used to be a second
// migration here that fired SHOW TABLES + SHOW COLUMNS on every request.

// Register Activation and Deactivation Hooks.
register_activation_hook( __FILE__, 'eg_care_activate_plugin' );
register_deactivation_hook( __FILE__, 'eg_care_deactivate_plugin' );

/**
 * Plugin activation operations.
 */
function eg_care_activate_plugin() {
	// Create Database Tables.
	\EGCare\DB::create_tables();

	// Create the guarded directory for verification documents.
	\EGCare\SecureUploads::directory();

	// Setup Roles and Capabilities.
	\EGCare\Roles::add_roles();

	// Register CPT and taxonomy definitions so rewrite rules flush properly.
	\EGCare\CPT::register_post_types();
	\EGCare\CPT::register_taxonomies();

	flush_rewrite_rules();
}

/**
 * Plugin deactivation operations.
 */
function eg_care_deactivate_plugin() {
	// Tables and roles are kept intact to preserve data during update/deactivation.
	flush_rewrite_rules();
}

// Enqueue Admin Stylesheet.
add_action(
	'admin_enqueue_scripts',
	function ( $hook ) {
		// Only enqueue on EG Care admin pages or doctor post edit screens.
		if ( false !== strpos( $hook, 'eg-care' ) || ( ( 'post.php' === $hook || 'post-new.php' === $hook ) && 'doctors' === get_post_type() ) ) {
			wp_enqueue_style( 'eg-care-admin-style', EG_CARE_URL . 'assets/css/admin.css', array(), eg_care_asset_version( 'assets/css/admin.css' ) );
		}
	}
);

// Enqueue Frontend Stylesheet.
add_action(
	'wp_enqueue_scripts',
	function () {
		wp_enqueue_style( 'eg-care-style', EG_CARE_URL . 'assets/css/style.css', array(), eg_care_asset_version( 'assets/css/style.css' ) );
	}
);

// Auto-upgrade database schema if DB_VERSION changes.
add_action(
	'plugins_loaded',
	function () {
		if ( get_option( \EGCare\DB::DB_VERSION_OPTION ) !== \EGCare\DB::DB_VERSION ) {
			\EGCare\DB::create_tables();
		}
	}
);

// Bootstrap Components.
\EGCare\CPT::init();
\EGCare\Roles::init();
\EGCare\Shortcodes::init();
\EGCare\Nonce::init();
\EGCare\RateLimit::init();
\EGCare\SingleDoctor::init();
\EGCare\SpecialtyArchive::init();
\EGCare\Seo::init();
\EGCare\SearchRedirect::init();
\EGCare\Cache::init();
\EGCare\SecureUploads::init();
\EGCare\PrescriptionView::init();
\EGCare\Notifications::init();
\EGCare\AdminMenu::init();
\EGCare\AdminDoctors::init();
\EGCare\AdminPrescriptions::init();
\EGCare\RestApi::init();
\EGCare\Cron::init();

// Register cleanup on deactivation.
register_deactivation_hook( __FILE__, array( '\EGCare\Cron', 'clear_schedule' ) );
