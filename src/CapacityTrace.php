<?php
namespace WCBAD\Core;

final class CapacityTrace {
    /** @return array<string,mixed> */
    public static function trace( object $product, SlotQuery $query, int $end ): array {
        $required_methods = array(
            'get_blocks_in_range',
            'get_bookings_in_date_range',
            'get_available_quantity',
            'get_time_interval_in_minutes',
            'get_buffer_period_minutes',
            'get_apply_adjacent_buffer',
            'has_resources',
        );
        foreach ( $required_methods as $method ) {
            if ( ! method_exists( $product, $method ) ) {
                return self::unsupported( 'Missing WC_Product_Booking method: ' . $method );
            }
        }
        if ( ! function_exists( 'wc_bookings_get_block_minutes_array' ) || ! function_exists( 'wc_bookings_add_at_intersection' ) ) {
            return self::unsupported( 'WooCommerce Bookings minute-overlap helpers are unavailable.' );
        }

        $has_resources = (bool) $product->has_resources();

        $bookings_version = defined( 'WC_BOOKINGS_VERSION' ) ? (string) WC_BOOKINGS_VERSION : '';
        if ( $has_resources && '' !== $bookings_version && version_compare( $bookings_version, '3.10.0', '>=' ) ) {
            $shared_resource_quantity = self::shared_resource_quantity_state( $product );
            if ( true === $shared_resource_quantity ) {
                return self::unsupported( 'WooCommerce Bookings 3.10+ shared resource capacity is enabled. Native verdict remains authoritative; exact capacity attribution is intentionally fail-closed.' );
            }
            if ( null === $shared_resource_quantity ) {
                return self::unsupported( 'WooCommerce Bookings 3.10+ resource product detected, but shared resource capacity state cannot be read safely. Exact capacity attribution is intentionally fail-closed.' );
            }
        }

        if ( $has_resources && $query->resource_id <= 0 ) {
            return self::unsupported( 'Automatic/aggregate resource capacity is outside exact V1 attribution.' );
        }

        $booking_resource = null;
        $resource_id      = 0;
        if ( $query->resource_id > 0 ) {
            if ( ! method_exists( $product, 'get_resource' ) ) {
                return self::unsupported( 'Selected resource cannot be resolved.' );
            }
            $booking_resource = $product->get_resource( $query->resource_id );
            if ( ! is_object( $booking_resource ) || ! method_exists( $booking_resource, 'get_id' ) ) {
                return self::unsupported( 'Selected resource is invalid for this product.' );
            }
            $resource_id = (int) $booking_resource->get_id();
        }

        $interval = (int) ceil( (float) $product->get_time_interval_in_minutes() );
        if ( $interval <= 0 ) {
            return self::unsupported( 'Product interval is invalid.' );
        }

        $buffer_minutes = (int) $product->get_buffer_period_minutes();
        $buffer_seconds = $buffer_minutes * 60;
        $adjacent       = (bool) $product->get_apply_adjacent_buffer();
        $adjacent_minutes = $adjacent ? $buffer_minutes : 0;
        $adjacent_seconds = $adjacent_minutes * 60;

        try {
            $blocks = $product->get_blocks_in_range( $query->start, $end, array(), $resource_id );
        } catch ( \Throwable $e ) {
            return self::unsupported( 'Could not generate the native block range: ' . $e->getMessage() );
        }
        if ( ! is_array( $blocks ) || empty( $blocks ) || ! array_key_exists( $query->start, $blocks ) ) {
            return array(
                'supported' => true,
                'exact'     => false,
                'blocked'   => true,
                'parity'    => false,
                'code'      => 'no_native_block_generated',
                'reason'    => 'WooCommerce Bookings did not generate the requested start as a native booking block.',
            );
        }

        $lookup_start = $query->start + 1;
        $lookup_end   = $end + $buffer_seconds - 1;
        if ( $adjacent ) {
            $lookup_start -= 2 * $buffer_seconds;
            $lookup_end   += $adjacent_seconds + 1;
        }

        try {
            $existing_bookings = $product->get_bookings_in_date_range( $lookup_start, $lookup_end, $resource_id ?: null );
        } catch ( \Throwable $e ) {
            return self::unsupported( 'Could not load native bookings in the capacity window: ' . $e->getMessage() );
        }

        // Bookings 3.9.0/3.10.0 add existing booking start timestamps into the block map
        // before evaluating minute occupancy. Mirror that shape so parity is checked
        // against the same set and iteration order without reproducing rule generation.
        foreach ( (array) $existing_bookings as $existing_booking ) {
            if ( is_object( $existing_booking ) && method_exists( $existing_booking, 'get_start' ) ) {
                $booking_start_key = (int) $existing_booking->get_start();
                if ( ! isset( $blocks[ $booking_start_key ] ) ) {
                    $blocks[ $booking_start_key ] = 0;
                }
            }
        }

        try {
            $capacity = (int) $product->get_available_quantity( $booking_resource ?: '' );
        } catch ( \Throwable $e ) {
            return self::unsupported( 'Could not read native available quantity: ' . $e->getMessage() );
        }

        $requested_qty = 1;
        if ( method_exists( $product, 'has_person_qty_multiplier' ) && $product->has_person_qty_multiplier() ) {
            $requested_qty = max( 1, $query->persons );
        }

        $interval_with_buffer = $interval + $buffer_minutes + $adjacent_minutes;
        $block_reports = array();
        $min_available = null;
        $critical_report = null;
        $first_failing_report = null;

        foreach ( array_keys( $blocks ) as $block ) {
            $block = (int) $block;
            $block_start = $block - $adjacent_seconds;
            $occupancy = wc_bookings_get_block_minutes_array( $block, $interval );
            $booking_maps = array();

            foreach ( (array) $existing_bookings as $booking ) {
                if ( ! is_object( $booking ) || ! method_exists( $booking, 'is_intersecting_block' ) ) {
                    continue;
                }
                $intersect_end = strtotime( '+' . $interval_with_buffer . ' minutes', $block_start );
                if ( false === $intersect_end || ! $booking->is_intersecting_block( $block_start, $intersect_end ) ) {
                    continue;
                }

                $booking_product = method_exists( $booking, 'get_product' ) ? $booking->get_product() : null;
                if ( ! is_object( $booking_product ) ) {
                    continue;
                }

                $qty = 1;
                if ( method_exists( $booking_product, 'has_person_qty_multiplier' ) && $booking_product->has_person_qty_multiplier() && method_exists( $booking, 'get_persons_total' ) ) {
                    $qty = max( 1, (int) $booking->get_persons_total() );
                }

                $same_product = method_exists( $product, 'get_id' ) && method_exists( $booking_product, 'get_id' ) && (int) $product->get_id() === (int) $booking_product->get_id();
                $booking_buffer_seconds   = $same_product ? $buffer_seconds : 0;
                $booking_adjacent_seconds = $same_product ? $adjacent_seconds : 0;

                $booking_start = self::booking_timestamp( $booking, 'get_start_cached', 'get_start' );
                $booking_end   = self::booking_timestamp( $booking, 'get_end_cached', 'get_end' );
                if ( null === $booking_start || null === $booking_end ) {
                    continue;
                }
                $booking_start -= $booking_adjacent_seconds;
                $booking_interval = (int) ceil( ( $booking_end + $booking_buffer_seconds - $booking_start ) / 60 );
                if ( $booking_interval <= 0 ) {
                    continue;
                }
                $booking_minutes = wc_bookings_get_block_minutes_array( $booking_start, $booking_interval );

                if ( ! self::resource_counts( $product, $booking_resource, $resource_id, $booking ) ) {
                    continue;
                }

                $occupancy = wc_bookings_add_at_intersection( $occupancy, $booking_minutes, $qty );
                $booking_maps[] = array(
                    'booking' => $booking,
                    'minutes' => $booking_minutes,
                    'qty'     => $qty,
                );
            }

            $used      = empty( $occupancy ) ? 0 : max( $occupancy );
            $available = $capacity - $used;
            $critical_minutes = array();
            foreach ( $occupancy as $minute => $value ) {
                if ( $value === $used ) {
                    $critical_minutes[ $minute ] = true;
                }
            }

            $blockers = array();
            foreach ( $booking_maps as $booking_map ) {
                if ( empty( array_intersect_key( $booking_map['minutes'], $critical_minutes ) ) ) {
                    continue;
                }
                $booking = $booking_map['booking'];
                $blockers[] = array(
                    'booking_id' => method_exists( $booking, 'get_id' ) ? $booking->get_id() : null,
                    'status'     => method_exists( $booking, 'get_status' ) ? $booking->get_status() : null,
                    'resource_id'=> method_exists( $booking, 'get_resource_id' ) ? $booking->get_resource_id() : null,
                    'start'      => method_exists( $booking, 'get_start' ) ? $booking->get_start() : null,
                    'end'        => method_exists( $booking, 'get_end' ) ? $booking->get_end() : null,
                    'qty'        => $booking_map['qty'],
                );
            }

            $report = array(
                'block'            => $block,
                'capacity'         => $capacity,
                'used'             => $used,
                'available'        => $available,
                'requested'        => $requested_qty,
                'critical_minutes' => array_map( 'intval', array_keys( $critical_minutes ) ),
                'blockers'         => $blockers,
            );
            $block_reports[] = $report;

            if ( null === $min_available || $available < $min_available ) {
                $min_available   = $available;
                $critical_report = $report;
            }
            if ( null === $first_failing_report && $available < $requested_qty ) {
                $first_failing_report = $report;
            }
        }

        if ( null !== $first_failing_report ) {
            $critical_report = $first_failing_report;
        }

        $native = null;
        $native_error = null;
        if ( method_exists( $product, 'get_blocks_availability' ) ) {
            try {
                $native = $product->get_blocks_availability( $query->start, $end, $requested_qty, $booking_resource );
                if ( function_exists( 'is_wp_error' ) && is_wp_error( $native ) ) {
                    $native_error = $native->get_error_message();
                }
            } catch ( \Throwable $e ) {
                $native_error = $e->getMessage();
            }
        }

        $parity = false;
        if ( null !== $native ) {
            if ( function_exists( 'is_wp_error' ) && is_wp_error( $native ) ) {
                $parity = null !== $min_available && $min_available < $requested_qty;
            } elseif ( is_numeric( $native ) ) {
                $parity = null !== $min_available && (int) $native === (int) $min_available;
            } elseif ( false === $native ) {
                $parity = false;
            }
        }

        return array(
            'supported'       => true,
            'exact'           => $parity,
            'blocked'         => null !== $min_available ? $min_available < $requested_qty : null,
            'capacity'        => $capacity,
            'requested'       => $requested_qty,
            'remaining'       => $min_available,
            'critical_block'  => $critical_report,
            'blocks'          => $block_reports,
            'native_raw_type' => is_object( $native ) ? get_class( $native ) : gettype( $native ),
            'native_error'    => $native_error,
            'parity'          => $parity,
            'buffer_minutes'  => $buffer_minutes,
            'adjacent_buffer' => $adjacent,
        );
    }

    private static function resource_counts( object $product, $booking_resource, int $resource_id, object $booking ): bool {
        if ( ! $product->has_resources() ) {
            return true;
        }
        $booking_resource_id = method_exists( $booking, 'get_resource_id' ) ? (int) $booking->get_resource_id() : 0;
        if ( $booking_resource_id === $resource_id ) {
            return true;
        }
        if ( ! is_object( $booking_resource ) || ! method_exists( $booking_resource, 'has_qty' ) || $booking_resource->has_qty() ) {
            return false;
        }
        if ( ! method_exists( $booking, 'get_resource' ) ) {
            return false;
        }
        $existing_resource = $booking->get_resource();
        return is_object( $existing_resource ) && method_exists( $existing_resource, 'has_qty' ) && ! $existing_resource->has_qty();
    }

    private static function booking_timestamp( object $booking, string $cached_method, string $fallback_method ): ?int {
        try {
            if ( method_exists( $booking, $cached_method ) ) {
                return (int) $booking->{$cached_method}();
            }
            if ( method_exists( $booking, $fallback_method ) ) {
                return (int) $booking->{$fallback_method}();
            }
        } catch ( \Throwable $e ) {
            return null;
        }
        return null;
    }


    /** @return bool|null */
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

    /** @return array<string,mixed> */
    private static function unsupported( string $reason ): array {
        return array(
            'supported' => false,
            'exact'     => false,
            'blocked'   => null,
            'reason'    => $reason,
        );
    }
}
