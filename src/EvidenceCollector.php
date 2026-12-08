<?php
namespace WCBAD\Core;

final class EvidenceCollector {
    /** @return array<string,mixed> */
    public static function collect( object $product, SlotQuery $query, int $end ): array {
        return array(
            'runtime'         => RuntimeInspector::inspect( $product ),
            'product'         => self::product_evidence( $product, $query ),
            'core_validation' => CoreValidationTrace::validate( $product, $query, $end ),
            'rules'           => RuleTrace::trace( $product, $query, $end ),
            'capacity'        => CapacityTrace::trace( $product, $query, $end ),
        );
    }

    /** @return array<string,mixed> */
    private static function product_evidence( object $product, SlotQuery $query ): array {
        $get = static function( string $method, $default = null ) use ( $product ) {
            if ( ! method_exists( $product, $method ) ) {
                return $default;
            }
            try {
                return $product->{$method}();
            } catch ( \Throwable $e ) {
                return array( '_error' => $e->getMessage() );
            }
        };

        $resource_assignment = null;
        if ( method_exists( $product, 'is_resource_assignment_type' ) ) {
            try {
                if ( $product->is_resource_assignment_type( 'automatic' ) ) {
                    $resource_assignment = 'automatic';
                } elseif ( $product->is_resource_assignment_type( 'customer' ) ) {
                    $resource_assignment = 'customer';
                }
            } catch ( \Throwable $e ) {
                $resource_assignment = null;
            }
        }

        $resource_qty = null;
        if ( $query->resource_id > 0 && method_exists( $product, 'get_resource' ) ) {
            try {
                $resource = $product->get_resource( $query->resource_id );
                if ( is_object( $resource ) && method_exists( $resource, 'get_qty' ) ) {
                    $resource_qty = (int) $resource->get_qty();
                }
            } catch ( \Throwable $e ) {
                $resource_qty = null;
            }
        }

        return array(
            'bookings_version'      => defined( 'WC_BOOKINGS_VERSION' ) ? WC_BOOKINGS_VERSION : null,
            'runtime_class'         => get_class( $product ),
            'id'                    => method_exists( $product, 'get_id' ) ? $product->get_id() : $query->product_id,
            'duration_type'         => $get( 'get_duration_type' ),
            'duration_unit'         => $get( 'get_duration_unit' ),
            'duration'              => $get( 'get_duration' ),
            'default_availability'  => $get( 'get_default_availability' ),
            'min_date'              => $get( 'get_min_date' ),
            'max_date'              => $get( 'get_max_date' ),
            'qty'                   => $get( 'get_qty' ),
            'has_resources'         => (bool) $get( 'has_resources', false ),
            'resource_assignment'   => $resource_assignment,
            'selected_resource_qty' => $resource_qty,
            'shared_resource_quantity' => self::shared_resource_quantity_state( $product ),
            'has_persons'           => (bool) $get( 'has_persons', false ),
            'has_person_types'      => (bool) $get( 'has_person_types', false ),
            'person_qty_multiplier' => (bool) $get( 'has_person_qty_multiplier', false ),
            'min_persons'           => $get( 'get_min_persons' ),
            'max_persons'           => $get( 'get_max_persons' ),
            'restricted_days'       => $get( 'get_restricted_days' ),
            'buffer_period'         => $get( 'get_buffer_period' ),
            'buffer_minutes'        => $get( 'get_buffer_period_minutes' ),
            'adjacent_buffer'       => $get( 'get_apply_adjacent_buffer' ),
            'start_block_only'      => $get( 'get_check_start_block_only' ),
        );
    }

    /**
     * WooCommerce Bookings 3.10.0 introduced a product-level shared resource
     * allowance. The public docs describe the behavior, but this debugger must
     * not guess the internal accessor. Use known runtime accessors when present;
     * otherwise return null so downstream attribution can fail closed.
     *
     * @return bool|null
     */
    private static function shared_resource_quantity_state( object $product ): ?bool {
        $methods = array(
            'has_shared_resource_qty',
            'has_shared_resource_quantity',
            'get_has_shared_resource_qty',
            'get_has_shared_resource_quantity',
            'get_shared_resource_qty',
            'get_shared_resource_quantity',
        );

        foreach ( $methods as $method ) {
            if ( ! method_exists( $product, $method ) ) {
                continue;
            }
            try {
                return (bool) $product->{$method}();
            } catch ( \Throwable $e ) {
                return null;
            }
        }

        return null;
    }

}
