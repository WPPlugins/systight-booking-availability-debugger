<?php
namespace WCBAD\Admin;

use WCBAD\Core\Probe;
use WCBAD\Core\SlotQuery;

final class AdminPage {
    public const SLUG = 'systight-booking-availability-debugger';
    private const NONCE_ACTION = 'wcbad_diagnose_slot';
    private const AJAX_NONCE_ACTION = 'wcbad_load_resources';

    public static function register(): void {
        add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 99 );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
        add_action( 'wp_ajax_wcbad_load_resources', array( __CLASS__, 'ajax_load_resources' ) );
    }

    public static function add_menu(): void {
        add_submenu_page(
            'woocommerce',
            'Bookings Availability Debugger',
            'Availability Debugger',
            'manage_woocommerce',
            self::SLUG,
            array( __CLASS__, 'render' )
        );
    }

    public static function enqueue_assets( string $hook ): void {
        if ( 'woocommerce_page_' . self::SLUG !== $hook ) {
            return;
        }

        wp_enqueue_style( 'wcbad-admin', WCBAD_URL . 'assets/admin.css', array(), WCBAD_VERSION );
        wp_enqueue_script( 'wcbad-admin', WCBAD_URL . 'assets/admin.js', array(), WCBAD_VERSION, true );
        wp_localize_script(
            'wcbad-admin',
            'WCBAD_ADMIN',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( self::AJAX_NONCE_ACTION ),
            )
        );
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You do not have permission to use this tool.', 'systight-booking-availability-debugger' ) );
        }

        $values = array(
            'product_id'  => isset( $_POST['wcbad_product_id'] ) ? absint( wp_unslash( $_POST['wcbad_product_id'] ) ) : 0,
            'start'       => isset( $_POST['wcbad_start'] ) ? sanitize_text_field( wp_unslash( $_POST['wcbad_start'] ) ) : current_time( 'Y-m-d\TH:i' ),
            'resource_id' => isset( $_POST['wcbad_resource_id'] ) ? absint( wp_unslash( $_POST['wcbad_resource_id'] ) ) : 0,
            'persons'     => isset( $_POST['wcbad_persons'] ) ? max( 1, absint( wp_unslash( $_POST['wcbad_persons'] ) ) ) : 1,
        );

        $report = null;
        $error  = null;

        $request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ( 'POST' === strtoupper( $request_method ) && isset( $_POST['wcbad_submit'] ) ) {
            check_admin_referer( self::NONCE_ACTION, 'wcbad_nonce' );
            try {
                $query  = new SlotQuery( $values['product_id'], $values['start'], $values['resource_id'], $values['persons'] );
                $report = Probe::run( $query );
            } catch ( \Throwable $e ) {
                $error = $e->getMessage();
            }
        }

        $products  = self::bookable_products();
        $resources = $values['product_id'] ? self::resources_for_product( $values['product_id'] ) : array();

        echo '<div class="wrap wcbad-wrap">';
        echo '<h1>' . esc_html__( 'Booking Availability Debugger', 'systight-booking-availability-debugger' ) . '</h1>';
        echo '<p class="description">' . esc_html__( 'Read-only diagnosis. WooCommerce Bookings remains the authoritative availability engine.', 'systight-booking-availability-debugger' ) . '</p>';

        self::render_dependency_notice();

        if ( null !== $error ) {
            echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
        }

        self::render_form( $products, $resources, $values );

        if ( is_array( $report ) ) {
            self::render_report( $report );
        }

        echo '</div>';
    }

    public static function ajax_load_resources(): void {
        check_ajax_referer( self::AJAX_NONCE_ACTION, 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => 'Forbidden.' ), 403 );
        }

        $product_id = isset( $_POST['product_id'] ) ? absint( wp_unslash( $_POST['product_id'] ) ) : 0;
        $product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;
        if ( ! is_object( $product ) || ! is_a( $product, 'WC_Product_Booking' ) ) {
            wp_send_json_error( array( 'message' => 'Bookable product not found.' ), 404 );
        }

        $assignment = 'none';
        if ( method_exists( $product, 'has_resources' ) && $product->has_resources() ) {
            if ( method_exists( $product, 'is_resource_assignment_type' ) && $product->is_resource_assignment_type( 'automatic' ) ) {
                $assignment = 'automatic';
            } else {
                $assignment = 'customer';
            }
        }

        wp_send_json_success(
            array(
                'assignment' => $assignment,
                'resources'  => self::resources_for_product( $product_id ),
            )
        );
    }

    /** @return array<int,string> */
    private static function bookable_products(): array {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return array();
        }

        $ids = get_posts(
            array(
                'post_type'      => 'product',
                'post_status'    => array( 'publish', 'private', 'draft' ),
                'posts_per_page' => 300,
                'fields'         => 'ids',
                'orderby'        => 'title',
                'order'          => 'ASC',
                'tax_query'      => array(
                    array(
                        'taxonomy' => 'product_type',
                        'field'    => 'slug',
                        'terms'    => array( 'booking' ),
                    ),
                ),
            )
        );

        $result = array();
        foreach ( $ids as $id ) {
            $product = wc_get_product( $id );
            if ( is_object( $product ) && is_a( $product, 'WC_Product_Booking' ) ) {
                $result[ (int) $id ] = $product->get_name() . ' (#' . (int) $id . ')';
            }
        }
        return $result;
    }

    /** @return array<int,string> */
    private static function resources_for_product( int $product_id ): array {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return array();
        }
        $product = wc_get_product( $product_id );
        if ( ! is_object( $product ) || ! is_a( $product, 'WC_Product_Booking' ) || ! method_exists( $product, 'get_resources' ) ) {
            return array();
        }

        $result = array();
        try {
            foreach ( (array) $product->get_resources() as $resource ) {
                if ( ! is_object( $resource ) || ! method_exists( $resource, 'get_id' ) ) {
                    continue;
                }
                $id = (int) $resource->get_id();
                if ( $id <= 0 ) {
                    continue;
                }
                $name = method_exists( $resource, 'get_name' ) ? (string) $resource->get_name() : ( 'Resource #' . $id );
                $result[ $id ] = $name . ' (#' . $id . ')';
            }
        } catch ( \Throwable $e ) {
            return array();
        }
        return $result;
    }

    private static function render_dependency_notice(): void {
        if ( ! function_exists( 'wc_get_product' ) ) {
            echo '<div class="notice notice-error"><p>' . esc_html__( 'WooCommerce must be active.', 'systight-booking-availability-debugger' ) . '</p></div>';
            return;
        }
        if ( ! defined( 'WC_BOOKINGS_VERSION' ) ) {
            echo '<div class="notice notice-error"><p>' . esc_html__( 'WooCommerce Bookings must be active.', 'systight-booking-availability-debugger' ) . '</p></div>';
            return;
        }
        if ( ! in_array( (string) WC_BOOKINGS_VERSION, array( '3.9.0', '3.10.0' ), true ) ) {
            echo '<div class="notice notice-warning"><p>' . sprintf(
                /* translators: %s: detected WooCommerce Bookings version. */
                esc_html__( 'Exact attribution is compatibility-validated only for WooCommerce Bookings 3.9.0 and 3.10.0. Detected: %s', 'systight-booking-availability-debugger' ),
                esc_html( (string) WC_BOOKINGS_VERSION )
            ) . '</p></div>';
        }
    }

    /** @param array<int,string> $products @param array<int,string> $resources @param array<string,mixed> $values */
    private static function render_form( array $products, array $resources, array $values ): void {
        echo '<form method="post" class="wcbad-panel wcbad-form">';
        wp_nonce_field( self::NONCE_ACTION, 'wcbad_nonce' );
        echo '<div class="wcbad-grid">';

        echo '<label><span>' . esc_html__( 'Bookable product', 'systight-booking-availability-debugger' ) . '</span><select name="wcbad_product_id" id="wcbad-product" required>';
        echo '<option value="">' . esc_html__( 'Select a product', 'systight-booking-availability-debugger' ) . '</option>';
        foreach ( $products as $id => $label ) {
            echo '<option value="' . esc_attr( (string) $id ) . '" ' . selected( (int) $values['product_id'], (int) $id, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select></label>';

        echo '<label><span>' . esc_html__( 'Start', 'systight-booking-availability-debugger' ) . '</span><input type="datetime-local" name="wcbad_start" required value="' . esc_attr( (string) $values['start'] ) . '"><small>' . esc_html__( 'Use the store-local date and time. For day bookings, 00:00 is fine.', 'systight-booking-availability-debugger' ) . '</small></label>';

        echo '<label><span>' . esc_html__( 'Resource', 'systight-booking-availability-debugger' ) . '</span><select name="wcbad_resource_id" id="wcbad-resource"><option value="0">' . esc_html__( 'None / not selected', 'systight-booking-availability-debugger' ) . '</option>';
        foreach ( $resources as $id => $label ) {
            echo '<option value="' . esc_attr( (string) $id ) . '" ' . selected( (int) $values['resource_id'], (int) $id, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select><small id="wcbad-resource-note"></small></label>';

        echo '<label><span>' . esc_html__( 'Persons', 'systight-booking-availability-debugger' ) . '</span><input type="number" min="1" step="1" name="wcbad_persons" value="' . esc_attr( (string) $values['persons'] ) . '"></label>';
        echo '</div>';

        submit_button( __( 'Diagnose slot', 'systight-booking-availability-debugger' ), 'primary', 'wcbad_submit', false );
        echo '</form>';
    }

    private static function render_report( array $report ): void {
        $view = ReportPresenter::present( $report );
        $state_class = true === $view['available'] ? 'is-available' : ( false === $view['available'] ? 'is-unavailable' : 'is-unknown' );

        echo '<section class="wcbad-panel wcbad-report ' . esc_attr( $state_class ) . '">';
        echo '<div class="wcbad-report-head"><div><h2>' . esc_html( $view['headline'] ) . '</h2><p>' . esc_html( $view['reason'] ) . '</p></div>';
        echo '<div class="wcbad-badges"><span class="wcbad-badge">Attribution: ' . esc_html( $view['attribution'] ) . '</span><span class="wcbad-badge">Confidence: ' . esc_html( $view['confidence'] ) . '</span></div></div>';

        if ( ! empty( $view['evidence'] ) ) {
            echo '<h3>' . esc_html__( 'Evidence', 'systight-booking-availability-debugger' ) . '</h3><ul>';
            foreach ( $view['evidence'] as $line ) {
                echo '<li>' . esc_html( $line ) . '</li>';
            }
            echo '</ul>';
        }

        if ( ! empty( $view['bookings'] ) ) {
            echo '<h3>' . esc_html__( 'Bookings consuming critical capacity', 'systight-booking-availability-debugger' ) . '</h3>';
            echo '<table class="widefat striped"><thead><tr><th>ID</th><th>Status</th><th>Qty</th><th>Resource</th><th>Start</th><th>End</th></tr></thead><tbody>';
            foreach ( $view['bookings'] as $booking ) {
                $booking_id = absint( $booking['booking_id'] ?? 0 );
                $edit_link  = $booking_id ? get_edit_post_link( $booking_id ) : '';
                echo '<tr>';
                echo '<td>' . ( $edit_link ? '<a href="' . esc_url( $edit_link ) . '">#' . esc_html( (string) $booking_id ) . '</a>' : esc_html( $booking_id ? '#' . $booking_id : '-' ) ) . '</td>';
                echo '<td>' . esc_html( (string) ( $booking['status'] ?? '-' ) ) . '</td>';
                echo '<td>' . esc_html( (string) ( $booking['qty'] ?? '-' ) ) . '</td>';
                echo '<td>' . esc_html( (string) ( $booking['resource_id'] ?? '-' ) ) . '</td>';
                echo '<td>' . esc_html( self::format_timestamp( $booking['start'] ?? null ) ) . '</td>';
                echo '<td>' . esc_html( self::format_timestamp( $booking['end'] ?? null ) ) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }

        if ( ! empty( $view['warnings'] ) ) {
            echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Exact attribution is not safe for every part of this result:', 'systight-booking-availability-debugger' ) . '</strong></p><ul>';
            foreach ( $view['warnings'] as $warning ) {
                echo '<li>' . esc_html( $warning ) . '</li>';
            }
            echo '</ul></div>';
        }

        echo '<details class="wcbad-technical"><summary>' . esc_html__( 'Technical details', 'systight-booking-availability-debugger' ) . '</summary><pre>' . esc_html( (string) wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</pre></details>';
        echo '</section>';
    }

    private static function format_timestamp( $timestamp ): string {
        if ( ! is_numeric( $timestamp ) || (int) $timestamp <= 0 ) {
            return '-';
        }
        return function_exists( 'date_i18n' ) ? date_i18n( 'Y-m-d H:i:s', (int) $timestamp ) : gmdate( 'Y-m-d H:i:s', (int) $timestamp );
    }
}
