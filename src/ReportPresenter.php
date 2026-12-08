<?php
namespace WCBAD\Admin;

final class ReportPresenter {
    /** @return array<string,mixed> */
    public static function present( array $report ): array {
        $explanation = isset( $report['explanation'] ) && is_array( $report['explanation'] ) ? $report['explanation'] : array();
        $available   = $explanation['authoritative_available'] ?? null;
        $attribution = (string) ( $explanation['attribution_level'] ?? 'unknown' );
        $causes      = isset( $explanation['causes'] ) && is_array( $explanation['causes'] ) ? $explanation['causes'] : array();
        $warnings    = isset( $explanation['warnings'] ) && is_array( $explanation['warnings'] ) ? $explanation['warnings'] : array();
        $availability_evidence = isset( $explanation['availability_evidence'] ) && is_array( $explanation['availability_evidence'] ) ? $explanation['availability_evidence'] : array();

        $headline = null === $available ? 'Verdict unavailable' : ( $available ? 'Available' : 'Unavailable' );
        $reason   = null;
        $evidence = array();
        $bookings = array();

        if ( true === $available ) {
            $reason = 'WooCommerce Bookings reports this slot as available.';
            foreach ( $availability_evidence as $item ) {
                if ( ! is_array( $item ) ) {
                    continue;
                }
                $code = (string) ( $item['code'] ?? '' );
                if ( 'winning_availability_rule_allows' === $code ) {
                    $winner = $item['winning_rule']['rule'] ?? array();
                    $source = (string) ( $winner['source_ref'] ?? 'Availability rule' );
                    $line = $source . ' allows this interval';
                    if ( array_key_exists( 'priority', $winner ) ) {
                        $line .= ' at priority ' . (string) $winner['priority'];
                    }
                    $evidence[] = $line . '.';
                } elseif ( 'default_availability_allows' === $code ) {
                    $evidence[] = 'Default availability allows this interval.';
                } elseif ( 'sufficient_capacity' === $code ) {
                    if ( null !== ( $item['capacity'] ?? null ) ) {
                        $evidence[] = 'Capacity: ' . (string) $item['capacity'];
                    }
                    if ( null !== ( $item['remaining'] ?? null ) ) {
                        $evidence[] = 'Remaining: ' . (string) $item['remaining'];
                    }
                    if ( null !== ( $item['requested'] ?? null ) ) {
                        $evidence[] = 'Requested: ' . (string) $item['requested'];
                    }
                    if ( ! empty( $item['parity'] ) ) {
                        $evidence[] = 'Capacity evidence matches native get_blocks_availability().';
                    }
                }
            }
        } elseif ( false === $available && ! empty( $causes ) ) {
            $primary = $causes[0];
            $code    = (string) ( $primary['code'] ?? '' );

            if ( 'native_validation_blocker' === $code ) {
                $reason = (string) ( $primary['message'] ?? 'WooCommerce Bookings rejected the request before slot availability was evaluated.' );
                $evidence[] = 'Source: WC_Product_Booking::is_bookable()';
            } elseif ( 'winning_availability_rule' === $code ) {
                $winner = $primary['winning_rule']['rule'] ?? array();
                $source = (string) ( $winner['source_ref'] ?? 'Availability rule' );
                $priority = array_key_exists( 'priority', $winner ) ? (string) $winner['priority'] : null;
                $value = $primary['winning_rule']['value'] ?? null;
                $reason = $source . ( false === $value ? ' blocks this slot.' : ' is the winning availability rule.' );
                if ( null !== $priority ) {
                    $evidence[] = 'Priority: ' . $priority;
                }
                if ( isset( $winner['type'] ) ) {
                    $evidence[] = 'Rule type: ' . (string) $winner['type'];
                }
                if ( isset( $winner['range'] ) ) {
                    $evidence[] = 'Rule range: ' . self::compact_value( $winner['range'] );
                }
                $evidence[] = 'Rule attribution was checked against the native WooCommerce Bookings rule verdict.';
            } elseif ( 'default_availability_blocks' === $code ) {
                $reason = 'No matching availability rule made this interval bookable, so the product default availability blocks it.';
                $evidence[] = 'Default availability: unavailable';
            } elseif ( 'availability_rules_block_interval' === $code ) {
                $reason = 'Availability rules block this interval, but the exact winning rule cannot be safely attributed in this configuration.';
                if ( ! empty( $primary['reason'] ) ) {
                    $evidence[] = (string) $primary['reason'];
                }
            } elseif ( 'native_block_not_generated' === $code ) {
                $reason = (string) ( $primary['message'] ?? 'WooCommerce Bookings did not generate this start as a valid booking block.' );
                $evidence[] = 'This identifies the failing category, but not the exact configuration that prevented block generation.';
            } elseif ( 'insufficient_capacity' === $code ) {
                $capacity       = $primary['capacity'] ?? null;
                $remaining      = $primary['remaining'] ?? null;
                $requested      = $primary['requested'] ?? null;
                $buffer_minutes = max( 0, (int) ( $primary['buffer_minutes'] ?? 0 ) );
                $adjacent       = ! empty( $primary['adjacent_buffer'] );
                $critical       = isset( $primary['critical_block'] ) && is_array( $primary['critical_block'] ) ? $primary['critical_block'] : array();

                foreach ( (array) ( $critical['blockers'] ?? array() ) as $booking ) {
                    if ( is_array( $booking ) ) {
                        $bookings[] = $booking;
                    }
                }

                $buffer_blocker = self::buffer_blocker_summary( $critical, $bookings, $buffer_minutes );
                if ( null !== $buffer_blocker ) {
                    $reason = $buffer_blocker;
                } else {
                    $reason = 'There is not enough remaining capacity for this request.';
                }

                if ( null !== $capacity ) {
                    $evidence[] = 'Capacity: ' . (string) $capacity;
                }
                if ( null !== $remaining ) {
                    $evidence[] = 'Remaining: ' . (string) $remaining;
                }
                if ( null !== $requested ) {
                    $evidence[] = 'Requested: ' . (string) $requested;
                }
                if ( $buffer_minutes > 0 ) {
                    $evidence[] = 'Buffer: ' . $buffer_minutes . ' minutes' . ( $adjacent ? ' with adjacent buffer enabled.' : '.' );
                }
                if ( ! empty( $primary['parity'] ) ) {
                    $evidence[] = 'Capacity attribution matches native get_blocks_availability().';
                }
            } else {
                $reason = 'WooCommerce Bookings reports this slot as unavailable.';
            }
        } else {
            $reason = (string) ( $explanation['safe_claim'] ?? 'The exact cause is not safely attributable.' );
        }

        return array(
            'headline'    => $headline,
            'available'   => $available,
            'attribution' => $attribution,
            'confidence'  => (string) ( $explanation['confidence'] ?? 'unknown' ),
            'reason'      => $reason,
            'evidence'    => $evidence,
            'bookings'    => $bookings,
            'warnings'    => array_values( array_map( 'strval', $warnings ) ),
            'safe_claim'  => (string) ( $explanation['safe_claim'] ?? '' ),
        );
    }

    /** @param array<string,mixed> $critical @param array<int,array<string,mixed>> $bookings */
    private static function buffer_blocker_summary( array $critical, array $bookings, int $buffer_minutes ): ?string {
        if ( $buffer_minutes <= 0 || empty( $bookings ) ) {
            return null;
        }

        $block_start = isset( $critical['block'] ) && is_numeric( $critical['block'] ) ? (int) $critical['block'] : 0;
        if ( $block_start <= 0 ) {
            return null;
        }

        $buffer_seconds = $buffer_minutes * 60;
        foreach ( $bookings as $booking ) {
            $booking_end = isset( $booking['end'] ) && is_numeric( $booking['end'] ) ? (int) $booking['end'] : 0;
            if ( $booking_end <= 0 || $booking_end > $block_start ) {
                continue;
            }

            $gap = $block_start - $booking_end;
            if ( $gap > $buffer_seconds ) {
                continue;
            }

            $booking_id = isset( $booking['booking_id'] ) ? absint( $booking['booking_id'] ) : 0;
            $label      = $booking_id > 0 ? 'Booking #' . $booking_id : 'An existing booking';
            return $label . ' ends before this slot, but its ' . $buffer_minutes . '-minute buffer still consumes the required capacity.';
        }

        return null;
    }

    private static function compact_value( $value ): string {
        if ( is_scalar( $value ) || null === $value ) {
            return (string) $value;
        }
        if ( function_exists( 'wp_json_encode' ) ) {
            return (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
        }
        return (string) json_encode( $value, JSON_UNESCAPED_SLASHES );
    }
}
