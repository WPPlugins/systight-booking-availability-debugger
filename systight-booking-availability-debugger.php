<?php
/**
 * Plugin Name: Systight Booking Availability Debugger
 * Description: Read-only admin diagnostics explaining why a WooCommerce Bookings slot is available or unavailable.
 * Version: 0.1.8
 * Author: Systight
 * Author URI: https://systight.com/
 * Text Domain: systight-booking-availability-debugger
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 10.6
 * WC tested up to: 11.0
 */

defined( 'ABSPATH' ) || exit;

add_action(
    'before_woocommerce_init',
    static function() {
        if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
        }
    }
);

define( 'WCBAD_VERSION', '0.1.8' );
define( 'WCBAD_FILE', __FILE__ );
define( 'WCBAD_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCBAD_URL', plugin_dir_url( __FILE__ ) );

require_once WCBAD_PATH . 'src/BookingClock.php';
require_once WCBAD_PATH . 'src/SlotQuery.php';
require_once WCBAD_PATH . 'src/RuntimeInspector.php';
require_once WCBAD_PATH . 'src/CoreVerdictAdapter.php';
require_once WCBAD_PATH . 'src/CoreValidationTrace.php';
require_once WCBAD_PATH . 'src/RuleTrace.php';
require_once WCBAD_PATH . 'src/CapacityTrace.php';
require_once WCBAD_PATH . 'src/EvidenceCollector.php';
require_once WCBAD_PATH . 'src/ExplanationEngine.php';
require_once WCBAD_PATH . 'src/Probe.php';
require_once WCBAD_PATH . 'src/ReportPresenter.php';
require_once WCBAD_PATH . 'src/AdminPage.php';

add_action(
    'plugins_loaded',
    static function() {
        WCBAD\Admin\AdminPage::register();
    }
);

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command(
        'wc-bookings-debugger diagnose',
        static function( $args, $assoc_args ) {
            $product_id  = isset( $assoc_args['product_id'] ) ? (int) $assoc_args['product_id'] : 0;
            $start       = isset( $assoc_args['start'] ) ? (string) $assoc_args['start'] : '';
            $resource_id = isset( $assoc_args['resource_id'] ) ? (int) $assoc_args['resource_id'] : 0;
            $persons     = isset( $assoc_args['persons'] ) ? max( 1, (int) $assoc_args['persons'] ) : 1;

            try {
                $query  = new WCBAD\Core\SlotQuery( $product_id, $start, $resource_id, $persons );
                $report = WCBAD\Core\Probe::run( $query );
                WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
            } catch ( Throwable $e ) {
                WP_CLI::error( $e->getMessage() );
            }
        }
    );



}

/**
 * Programmatic, read-only diagnostic entrypoint.
 *
 * @return array<string,mixed>
 */
function wcbad_diagnose_slot( $product_id, $start, $resource_id = 0, $persons = 1 ) {
    $query = new WCBAD\Core\SlotQuery( (int) $product_id, (string) $start, (int) $resource_id, max( 1, (int) $persons ) );
    return WCBAD\Core\Probe::run( $query );
}
