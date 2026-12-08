<?php
namespace WCBAD\Core;

final class BookingClock {
    /**
     * WooCommerce Bookings 3.9.0 represents selected local wall time using the
     * legacy WordPress timestamp convention. Treat the submitted wall clock as
     * UTC when creating the numeric timestamp so date/gmdate map back to the
     * same local components Bookings evaluates internally.
     */
    public static function parse_local( string $value ): int {
        $value = trim( str_replace( 'T', ' ', $value ) );
        $formats = array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d' );

        foreach ( $formats as $format ) {
            $date = \DateTimeImmutable::createFromFormat( '!' . $format, $value, new \DateTimeZone( 'UTC' ) );
            $errors = \DateTimeImmutable::getLastErrors();
            if ( false !== $date && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ) {
                return $date->getTimestamp();
            }
        }

        throw new \InvalidArgumentException( 'start must use YYYY-MM-DD or YYYY-MM-DD HH:MM.' );
    }

    public static function format_local( int $timestamp, string $format = 'Y-m-d H:i:s' ): string {
        return gmdate( $format, $timestamp );
    }

    public static function add_fixed_duration( int $start, int $duration, string $unit ): int {
        if ( $duration <= 0 || ! in_array( $unit, array( 'minute', 'hour', 'day' ), true ) ) {
            throw new \InvalidArgumentException( 'Unsupported fixed duration.' );
        }

        $date = ( new \DateTimeImmutable( '@' . $start ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
        $end  = $date->modify( '+' . $duration . ' ' . $unit );
        if ( false === $end ) {
            throw new \RuntimeException( 'Could not derive booking end timestamp.' );
        }

        $timestamp = $end->getTimestamp();
        return 'day' === $unit ? $timestamp - 1 : $timestamp;
    }
}
