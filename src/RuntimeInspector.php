<?php
namespace WCBAD\Core;

final class RuntimeInspector {
    /** @return array<string,mixed> */
    public static function inspect( object $product ): array {
        $candidate_methods = array(
            'is_bookable',
            'get_available_bookings',
            'get_blocks_availability',
            'get_blocks_in_range',
            'get_available_blocks',
            'get_bookings_in_date_range',
            'get_available_quantity',
            'check_availability_rules_against_time',
            'check_availability_rules_against_date',
            'get_availability_rules',
            'get_default_availability',
            'set_default_date_availability',
            'get_duration',
            'get_duration_type',
            'get_duration_unit',
            'get_min_date',
            'get_max_date',
            'get_qty',
            'has_resources',
            'get_resource',
            'get_resources',
            'is_resource_assignment_type',
            'has_persons',
            'has_person_types',
            'has_person_qty_multiplier',
            'get_min_persons',
            'get_max_persons',
            'get_restricted_days',
            'get_buffer_period',
            'get_buffer_period_minutes',
            'get_apply_adjacent_buffer',
            'get_check_start_block_only',
        );

        $methods = array();
        foreach ( $candidate_methods as $method ) {
            $methods[ $method ] = self::inspect_method( $product, $method );
        }

        $classes = array();
        foreach ( array( 'WC_Product_Booking_Rule_Manager', 'WC_Booking_Data_Store', 'WC_Bookings_Controller' ) as $class ) {
            $classes[ $class ] = class_exists( $class );
        }

        $rule_manager_methods = array();
        if ( class_exists( 'WC_Product_Booking_Rule_Manager' ) ) {
            foreach ( array( 'process_availability_rules', 'check_range_availability_rules', 'check_availability_rules_against_time', 'check_availability_rules_against_date', 'sort_rules_callback', 'does_rule_apply', 'check_timestamp_against_rule' ) as $method ) {
                $rule_manager_methods[ $method ] = self::inspect_method( 'WC_Product_Booking_Rule_Manager', $method );
            }
        }

        return array(
            'bookings_version'       => defined( 'WC_BOOKINGS_VERSION' ) ? WC_BOOKINGS_VERSION : null,
            'php_default_timezone'    => date_default_timezone_get(),
            'product_class'          => get_class( $product ),
            'current_verdict_function'=> function_exists( 'wc_bookings_get_total_available_bookings_for_range' ),
            'methods'                => $methods,
            'classes'                => $classes,
            'rule_manager_methods'   => $rule_manager_methods,
            'filters'                => array(
                'date_bookable' => function_exists( 'has_filter' ) ? has_filter( 'woocommerce_bookings_is_date_bookable' ) : null,
                'rules'         => function_exists( 'has_filter' ) ? has_filter( 'woocommerce_booking_get_availability_rules' ) : null,
                'quantity'      => function_exists( 'has_filter' ) ? has_filter( 'woocommerce_bookings_get_available_quantity' ) : null,
                'date_range_query' => function_exists( 'has_filter' ) ? has_filter( 'woocommerce_bookings_in_date_range_query' ) : null,
                'posted_data'      => function_exists( 'has_filter' ) ? has_filter( 'woocommerce_booking_form_get_posted_data' ) : null,
                'available_blocks' => function_exists( 'has_filter' ) ? has_filter( 'wc_bookings_product_get_available_blocks' ) : null,
            ),
        );
    }

    /** @return array<string,mixed> */
    private static function inspect_method( $target, string $method ): array {
        if ( ! method_exists( $target, $method ) ) {
            return array( 'exists' => false );
        }
        try {
            $ref = new \ReflectionMethod( $target, $method );
            $params = array();
            foreach ( $ref->getParameters() as $param ) {
                $params[] = array(
                    'name'     => $param->getName(),
                    'required' => ! $param->isOptional(),
                );
            }
            return array(
                'exists'     => true,
                'public'     => $ref->isPublic(),
                'static'     => $ref->isStatic(),
                'parameters' => $params,
            );
        } catch ( \ReflectionException $e ) {
            return array( 'exists' => true, 'reflection_error' => $e->getMessage() );
        }
    }
}
