<?php
namespace WCBAD\Core;

final class CoreValidationTrace {
    /** @return array<string,mixed> */
    public static function validate( object $product, SlotQuery $query, int $end ): array {
        if ( ! method_exists( $product, 'is_bookable' ) ) {
            return self::unsupported( 'WC_Product_Booking::is_bookable() is unavailable.' );
        }
        if ( method_exists( $product, 'get_duration_type' ) && 'fixed' !== (string) $product->get_duration_type() ) {
            return self::unsupported( 'End-to-end validation is guaranteed only for fixed-duration V1 products.' );
        }
        if ( method_exists( $product, 'has_person_types' ) && $product->has_person_types() ) {
            return self::unsupported( 'Person-type distribution is not represented by the current SlotQuery.' );
        }

        $unit = method_exists( $product, 'get_duration_unit' ) ? (string) $product->get_duration_unit() : '';
        $qty  = 1;
        if ( method_exists( $product, 'has_person_qty_multiplier' ) && $product->has_person_qty_multiplier() ) {
            $qty = max( 1, $query->persons );
        }

        $time = in_array( $unit, array( 'minute', 'hour' ), true ) ? BookingClock::format_local( $query->start, 'G:i' ) : '';
        $has_persons = method_exists( $product, 'has_persons' ) && $product->has_persons();
        $persons = $has_persons ? array( 0 => max( 1, $query->persons ) ) : array();

        $data = array(
            '_date'          => BookingClock::format_local( $query->start, 'Y-m-d' ),
            'date'           => BookingClock::format_local( $query->start, 'Y-m-d' ),
            '_time'          => $time,
            'time'           => $time,
            '_duration'      => 0,
            '_duration_unit' => $unit,
            '_resource_id'   => $query->resource_id,
            '_qty'           => $qty,
            '_persons'       => $persons,
            '_start_date'    => $query->start,
            '_end_date'      => $end,
        );

        try {
            $result = $product->is_bookable( $data );
        } catch ( \Throwable $e ) {
            return self::unsupported( 'Native is_bookable() threw: ' . $e->getMessage() );
        }

        if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) {
            $error_message   = (string) $result->get_error_message();
            $generic_message = 'Sorry, the selected block is not available';

            // We intentionally compare against WooCommerce Bookings' own localized
            // generic message without registering its text domain as ours.
            if ( function_exists( 'get_translations_for_domain' ) ) {
                $translations = get_translations_for_domain( 'woocommerce-bookings' );
                if ( is_object( $translations ) && method_exists( $translations, 'translate' ) ) {
                    $translated = $translations->translate( $generic_message );
                    if ( is_string( $translated ) && '' !== $translated ) {
                        $generic_message = $translated;
                    }
                }
            }

            return array(
                'supported' => true,
                'bookable'  => false,
                'error'     => $error_message,
                'code'      => $result->get_error_code(),
                // Compare against the same translatable string Bookings uses.
                // Never infer this stage from an English substring because the
                // store/admin locale may not be English.
                'generic_unavailable' => $error_message === $generic_message,
            );
        }

        return array(
            'supported' => true,
            'bookable'  => true === $result,
            'error'     => null,
            'code'      => null,
            'generic_unavailable' => false,
        );
    }

    /** @return array<string,mixed> */
    private static function unsupported( string $reason ): array {
        return array(
            'supported' => false,
            'bookable'  => null,
            'reason'    => $reason,
        );
    }
}
