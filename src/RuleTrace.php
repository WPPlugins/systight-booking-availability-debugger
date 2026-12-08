<?php
namespace WCBAD\Core;

final class RuleTrace {
    /**
     * Trace the exact availability rules that affect a fixed-duration request by
     * asking WooCommerce Bookings' own rule engine to evaluate one processed rule
     * at a time. No rule-matching logic is reimplemented here.
     *
     * @return array<string,mixed>
     */
    public static function trace( object $product, SlotQuery $query, int $end ): array {
        if ( ! method_exists( $product, 'get_duration_type' ) || 'fixed' !== (string) $product->get_duration_type() ) {
            return self::unsupported( 'Only fixed-duration products are traced exactly in V1.' );
        }
        if ( ! method_exists( $product, 'get_duration_unit' ) ) {
            return self::unsupported( 'Product duration unit is unavailable.' );
        }
        if ( ! method_exists( $product, 'get_availability_rules' ) || ! method_exists( $product, 'set_default_date_availability' ) ) {
            return self::unsupported( 'Required public WC_Product_Booking rule methods are unavailable.' );
        }
        if ( ! function_exists( 'add_filter' ) || ! function_exists( 'remove_filter' ) ) {
            return self::unsupported( 'WordPress filter API is unavailable.' );
        }

        $unit = (string) $product->get_duration_unit();
        if ( ! in_array( $unit, array( 'minute', 'hour', 'day' ), true ) ) {
            return self::unsupported( 'Duration unit is outside the exact V1 rule-trace scope: ' . $unit );
        }

        try {
            $rules = $product->get_availability_rules( $query->resource_id );
        } catch ( \Throwable $e ) {
            return self::unsupported( 'Could not read processed availability rules: ' . $e->getMessage() );
        }

        if ( ! is_array( $rules ) ) {
            return self::unsupported( 'Processed availability rules did not return an array.' );
        }

        $default = method_exists( $product, 'get_default_availability' ) ? (bool) $product->get_default_availability() : null;
        $external_rule_filter = function_exists( 'has_filter' ) && false !== has_filter( 'woocommerce_booking_get_availability_rules' );
        $external_date_filter = function_exists( 'has_filter' ) && false !== has_filter( 'woocommerce_bookings_is_date_bookable' );

        if ( in_array( $unit, array( 'minute', 'hour' ), true ) ) {
            $segment = self::trace_segment( $product, $rules, $query->start, $end, $query->resource_id, 'time' );
            $has_rrule = self::segment_has_rule_type( $segment, 'rrule' );
            $exact   = ! empty( $segment['supported'] ) && ! empty( $segment['parity'] ) && ! $external_rule_filter && ! $has_rrule;
            return array(
                'supported'            => ! empty( $segment['supported'] ),
                'exact'                => $exact,
                'mode'                 => 'time',
                'default_availability' => $default,
                'processed_rule_count' => count( $rules ),
                'segments'             => array( $segment ),
                'winning_rule'         => $segment['winning_rule'] ?? null,
                'rules_verdict'        => $segment['verdict'] ?? null,
                'external_rule_filter' => $external_rule_filter,
                'reason'               => $external_rule_filter ? 'A woocommerce_booking_get_availability_rules filter is active, so exact rule attribution is fail-closed.' : ( $has_rrule ? 'An rrule-based availability rule is active; calendar-derived rules are outside exact V1 attribution.' : ( $segment['reason'] ?? null ) ),
            );
        }

        // Day-based availability uses the same dates as
        // wc_bookings_get_total_available_bookings_for_range().
        $segments   = array();
        $check_date = $query->start;
        $start_only = method_exists( $product, 'get_check_start_block_only' ) && (bool) $product->get_check_start_block_only();

        while ( $check_date < $end ) {
            $segments[] = self::trace_segment( $product, $rules, $check_date, $check_date, $query->resource_id, 'date' );
            if ( $start_only ) {
                break;
            }
            $next = strtotime( '+1 day', $check_date );
            if ( false === $next || $next <= $check_date ) {
                return self::unsupported( 'Could not advance the day rule trace.' );
            }
            $check_date = $next;
        }

        if ( ! $start_only ) {
            $segments[] = self::trace_segment( $product, $rules, $end, $end, $query->resource_id, 'date' );
        }

        $overall = true;
        $winner  = null;
        $all_supported = true;
        $all_parity = true;
        foreach ( $segments as $segment ) {
            if ( empty( $segment['supported'] ) ) {
                $all_supported = false;
            }
            if ( empty( $segment['parity'] ) ) {
                $all_parity = false;
            }
            if ( false === ( $segment['verdict'] ?? null ) ) {
                $overall = false;
                if ( null === $winner ) {
                    $winner = $segment['winning_rule'] ?? null;
                }
            }
        }

        $has_rrule = false;
        foreach ( $segments as $segment ) {
            if ( self::segment_has_rule_type( $segment, 'rrule' ) ) {
                $has_rrule = true;
                break;
            }
        }

        return array(
            'supported'            => $all_supported,
            'exact'                => $all_supported && $all_parity && ! $external_date_filter && ! $external_rule_filter && ! $has_rrule,
            'mode'                 => 'date',
            'default_availability' => $default,
            'processed_rule_count' => count( $rules ),
            'segments'             => $segments,
            'winning_rule'         => $winner,
            'rules_verdict'        => $overall,
            'external_rule_filter' => $external_rule_filter,
            'external_date_filter' => $external_date_filter,
            'reason'               => $external_date_filter ? 'A woocommerce_bookings_is_date_bookable filter is active, so date-rule attribution is fail-closed.' : ( $external_rule_filter ? 'A woocommerce_booking_get_availability_rules filter is active, so exact rule attribution is fail-closed.' : ( $has_rrule ? 'An rrule-based availability rule is active; calendar-derived rules are outside exact V1 attribution.' : null ) ),
        );
    }

    /** @return array<string,mixed> */
    private static function trace_segment( object $product, array $rules, int $start, int $end, int $resource_id, string $mode ): array {
        $applicable = array();
        $verdict    = method_exists( $product, 'get_default_availability' ) ? (bool) $product->get_default_availability() : false;

        foreach ( array_values( $rules ) as $index => $rule ) {
            if ( ! is_array( $rule ) ) {
                continue;
            }
            $probe = self::probe_single_rule( $product, $rule, $start, $end, $resource_id, $mode );
            if ( empty( $probe['supported'] ) ) {
                return array(
                    'supported' => false,
                    'start'     => $start,
                    'end'       => $end,
                    'verdict'   => null,
                    'reason'    => $probe['reason'] ?? 'Single-rule probe failed.',
                );
            }
            if ( empty( $probe['applies'] ) ) {
                continue;
            }

            $verdict = (bool) $probe['value'];
            $applicable[] = array(
                'processed_index' => $index,
                'value'           => $verdict,
                'rule'            => self::summarize_rule( $rule ),
            );
        }

        $native_verdict = self::evaluate_full_rules( $product, $start, $end, $resource_id, $mode );
        $parity = null !== $native_verdict && $native_verdict === $verdict;

        return array(
            'supported'        => true,
            'start'            => $start,
            'end'              => $end,
            'verdict'          => $verdict,
            'native_verdict'   => $native_verdict,
            'parity'           => $parity,
            'applicable_rules' => $applicable,
            'winning_rule'     => empty( $applicable ) ? null : $applicable[ count( $applicable ) - 1 ],
        );
    }

    /** @return array<string,mixed> */
    private static function probe_single_rule( object $product, array $rule, int $start, int $end, int $resource_id, string $mode ): array {
        try {
            $available_probe = clone $product;
            $blocked_probe   = clone $product;
        } catch ( \Throwable $e ) {
            return array( 'supported' => false, 'reason' => 'WC_Product_Booking could not be cloned: ' . $e->getMessage() );
        }

        try {
            $available_probe->set_default_date_availability( 'available' );
            $blocked_probe->set_default_date_availability( 'non-available' );
        } catch ( \Throwable $e ) {
            return array( 'supported' => false, 'reason' => 'Could not set probe defaults on the cloned product: ' . $e->getMessage() );
        }

        $when_available = self::evaluate_with_only_rule( $available_probe, $rule, $start, $end, $resource_id, $mode );
        $when_blocked   = self::evaluate_with_only_rule( $blocked_probe, $rule, $start, $end, $resource_id, $mode );

        if ( null === $when_available || null === $when_blocked ) {
            return array( 'supported' => false, 'reason' => 'Native one-rule evaluation returned an indeterminate value.' );
        }

        // If the rule does not apply, the engine preserves the injected default,
        // yielding [true, false]. If it applies, both probes collapse to the same
        // rule value: [true, true] or [false, false].
        if ( $when_available !== $when_blocked ) {
            return array( 'supported' => true, 'applies' => false, 'value' => null );
        }

        return array( 'supported' => true, 'applies' => true, 'value' => $when_available );
    }

    private static function evaluate_full_rules( object $product, int $start, int $end, int $resource_id, string $mode ): ?bool {
        try {
            if ( 'time' === $mode ) {
                if ( ! method_exists( $product, 'check_availability_rules_against_time' ) ) {
                    return null;
                }
                return (bool) $product->check_availability_rules_against_time( $start, $end, $resource_id );
            }
            if ( ! method_exists( $product, 'check_availability_rules_against_date' ) ) {
                return null;
            }
            return (bool) $product->check_availability_rules_against_date( $start, $resource_id );
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    private static function evaluate_with_only_rule( object $product, array $rule, int $start, int $end, int $resource_id, string $mode ): ?bool {
        $callback = static function( $rules, $for_resource, $filtered_product ) use ( $product, $resource_id, $rule ) {
            if ( $filtered_product === $product && (int) $for_resource === (int) $resource_id ) {
                return array( $rule );
            }
            return $rules;
        };

        add_filter( 'woocommerce_booking_get_availability_rules', $callback, PHP_INT_MAX, 3 );
        try {
            if ( 'time' === $mode ) {
                if ( ! method_exists( $product, 'check_availability_rules_against_time' ) ) {
                    return null;
                }
                return (bool) $product->check_availability_rules_against_time( $start, $end, $resource_id );
            }
            if ( ! method_exists( $product, 'check_availability_rules_against_date' ) ) {
                return null;
            }
            return (bool) $product->check_availability_rules_against_date( $start, $resource_id );
        } catch ( \Throwable $e ) {
            return null;
        } finally {
            remove_filter( 'woocommerce_booking_get_availability_rules', $callback, PHP_INT_MAX );
        }
    }

    private static function segment_has_rule_type( array $segment, string $type ): bool {
        foreach ( (array) ( $segment['applicable_rules'] ?? array() ) as $applicable ) {
            if ( $type === ( $applicable['rule']['type'] ?? null ) ) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,mixed> */
    private static function summarize_rule( array $rule ): array {
        $summary = array();
        foreach ( array( 'type', 'priority', 'level', 'order', 'resource_id' ) as $key ) {
            if ( array_key_exists( $key, $rule ) ) {
                $summary[ $key ] = $rule[ $key ];
            }
        }
        if ( isset( $rule['range'] ) ) {
            $summary['range'] = $rule['range'];
        }

        $level = isset( $rule['level'] ) ? (string) $rule['level'] : 'unknown';
        $order = isset( $rule['order'] ) ? (int) $rule['order'] + 1 : null;
        if ( 'global' === $level ) {
            $store_calendar = defined( 'WC_BOOKINGS_ENABLE_STORE_AVAILABILITY_CALENDAR' ) && WC_BOOKINGS_ENABLE_STORE_AVAILABILITY_CALENDAR;
            $label = $store_calendar ? 'Store availability processed rule' : 'Store availability rule';
            $summary['source_ref'] = null === $order ? $label : $label . ' #' . $order;
            $summary['raw_store_rule_mapping'] = ! $store_calendar;
        } elseif ( 'product' === $level ) {
            $summary['source_ref'] = null === $order ? 'Product availability rule' : 'Product availability rule #' . $order;
        } elseif ( 'resource' === $level ) {
            $resource_id = isset( $rule['resource_id'] ) ? (int) $rule['resource_id'] : 0;
            $summary['source_ref'] = ( $resource_id ? 'Resource ' . $resource_id . ' ' : '' ) . ( null === $order ? 'availability rule' : 'availability rule #' . $order );
        }
        return $summary;
    }

    /** @return array<string,mixed> */
    private static function unsupported( string $reason ): array {
        return array(
            'supported'    => false,
            'exact'        => false,
            'winning_rule' => null,
            'rules_verdict'=> null,
            'reason'       => $reason,
        );
    }
}
