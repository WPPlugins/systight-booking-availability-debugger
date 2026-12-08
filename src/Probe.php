<?php
namespace WCBAD\Core;

final class Probe {
    /** @return array<string,mixed> */
    public static function run( SlotQuery $query ): array {
        if ( ! function_exists( 'wc_get_product' ) ) {
            throw new \RuntimeException( 'WooCommerce is not loaded.' );
        }
        if ( ! defined( 'WC_BOOKINGS_VERSION' ) ) {
            throw new \RuntimeException( 'WooCommerce Bookings is not loaded.' );
        }

        $product = wc_get_product( $query->product_id );
        if ( ! is_object( $product ) ) {
            throw new \RuntimeException( 'Product not found.' );
        }
        if ( ! is_a( $product, 'WC_Product_Booking' ) ) {
            throw new \RuntimeException( 'Selected product is not a WC_Product_Booking.' );
        }

        $end = self::derive_end( $product, $query->start );
        $runtime  = RuntimeInspector::inspect( $product );
        $core     = CoreVerdictAdapter::verdict( $product, $query, $end );
        $evidence = EvidenceCollector::collect( $product, $query, $end );
        $explain  = ExplanationEngine::explain( $query, $end, $core, $evidence );

        return array(
            'query' => array(
                'product_id'  => $query->product_id,
                'start'       => $query->start,
                'end'         => $end,
                'resource_id' => $query->resource_id,
                'persons'     => $query->persons,
            ),
            'runtime'     => $runtime,
            'core_verdict'=> $core,
            'evidence'    => $evidence,
            'explanation' => $explain,
        );
    }

    private static function derive_end( object $product, int $start ): int {
        if ( ! method_exists( $product, 'get_duration_type' ) || ! method_exists( $product, 'get_duration_unit' ) || ! method_exists( $product, 'get_duration' ) ) {
            throw new \RuntimeException( 'Cannot derive booking end from the current product API.' );
        }

        $type = (string) $product->get_duration_type();
        if ( 'fixed' !== $type ) {
            throw new \RuntimeException( 'Technical spike currently supports fixed duration only. Runtime duration type: ' . esc_html( $type ) );
        }

        $duration = max( 1, (int) $product->get_duration() );
        $unit = (string) $product->get_duration_unit();
        if ( ! in_array( $unit, array( 'minute', 'hour', 'day' ), true ) ) {
            throw new \RuntimeException( 'Technical spike does not support duration unit: ' . esc_html( $unit ) );
        }

        return BookingClock::add_fixed_duration( $start, $duration, $unit );
    }
}
