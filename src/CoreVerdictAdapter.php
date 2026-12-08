<?php
namespace WCBAD\Core;

final class CoreVerdictAdapter {
    /** @return array<string,mixed> */
    public static function verdict( object $product, SlotQuery $query, int $end ): array {
        $requested_qty = self::requested_quantity( $product, $query );

        // Current WooCommerce Bookings 3.9.0 entrypoint. The old product method is
        // deprecated and only delegates to this function.
        if ( function_exists( 'wc_bookings_get_total_available_bookings_for_range' ) ) {
            try {
                $result = wc_bookings_get_total_available_bookings_for_range(
                    $product,
                    $query->start,
                    $end,
                    $query->resource_id,
                    $requested_qty
                );
                return self::from_native_result(
                    $result,
                    'wc_bookings_get_total_available_bookings_for_range',
                    $requested_qty
                );
            } catch ( \Throwable $e ) {
                return array(
                    'available'     => null,
                    'source'        => 'wc_bookings_get_total_available_bookings_for_range',
                    'requested_qty' => $requested_qty,
                    'error'         => $e->getMessage(),
                );
            }
        }

        // Compatibility fallback for older Bookings versions only.
        if ( method_exists( $product, 'get_available_bookings' ) ) {
            try {
                $result = $product->get_available_bookings( $query->start, $end, $query->resource_id, $requested_qty );
                return self::from_native_result( $result, 'WC_Product_Booking::get_available_bookings (compatibility fallback)', $requested_qty );
            } catch ( \Throwable $e ) {
                return array(
                    'available'     => null,
                    'source'        => 'WC_Product_Booking::get_available_bookings (compatibility fallback)',
                    'requested_qty' => $requested_qty,
                    'error'         => $e->getMessage(),
                );
            }
        }

        return array(
            'available' => null,
            'source'    => null,
            'error'     => 'No supported native core verdict entrypoint was found at runtime.',
        );
    }

    private static function requested_quantity( object $product, SlotQuery $query ): int {
        if ( method_exists( $product, 'has_person_qty_multiplier' ) ) {
            try {
                if ( $product->has_person_qty_multiplier() ) {
                    return max( 1, $query->persons );
                }
            } catch ( \Throwable $e ) {
                return 1;
            }
        }
        return 1;
    }

    /** @return array<string,mixed> */
    private static function from_native_result( $result, string $source, int $requested_qty ): array {
        if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) {
            return array(
                'available'     => false,
                'source'        => $source,
                'requested_qty' => $requested_qty,
                'raw_type'      => 'WP_Error',
                'error'         => $result->get_error_message(),
            );
        }

        return array(
            'available'     => self::normalize_availability( $result ),
            'source'        => $source,
            'requested_qty' => $requested_qty,
            'raw_type'      => gettype( $result ),
            'raw'           => self::summarize_raw( $result ),
        );
    }

    private static function normalize_availability( $result ): ?bool {
        if ( is_bool( $result ) ) {
            return $result;
        }
        if ( is_int( $result ) || is_float( $result ) || ( is_string( $result ) && is_numeric( $result ) ) ) {
            return (float) $result > 0;
        }
        if ( is_array( $result ) ) {
            return ! empty( $result );
        }
        if ( null === $result ) {
            return false;
        }
        return null;
    }

    private static function summarize_raw( $value ) {
        if ( is_array( $value ) ) {
            return array_slice( $value, 0, 20, true );
        }
        if ( is_scalar( $value ) || null === $value ) {
            return $value;
        }
        return gettype( $value );
    }
}
