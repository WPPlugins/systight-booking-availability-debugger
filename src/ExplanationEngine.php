<?php
namespace WCBAD\Core;

final class ExplanationEngine {
    /** @return array<string,mixed> */
    public static function explain( SlotQuery $query, int $end, array $core, array $evidence ): array {
        $warnings   = array();
        $causes     = array();
        $secondary  = array();
        $product    = $evidence['product'] ?? array();
        $validation = $evidence['core_validation'] ?? array();
        $rules      = $evidence['rules'] ?? array();
        $capacity   = $evidence['capacity'] ?? array();

        if ( isset( $product['bookings_version'] ) && null !== $product['bookings_version'] && ! in_array( (string) $product['bookings_version'], array( '3.9.0', '3.10.0' ), true ) ) {
            $warnings[] = 'Exact V1 attribution has only been source-validated against WooCommerce Bookings 3.9.0 and 3.10.0. Runtime version: ' . (string) $product['bookings_version'];
        }
        if ( ! empty( $product['has_resources'] ) && '3.10.0' === (string) ( $product['bookings_version'] ?? '' ) ) {
            if ( true === ( $product['shared_resource_quantity'] ?? null ) ) {
                $warnings[] = 'WooCommerce Bookings 3.10.0 shared resource capacity is enabled. Exact capacity attribution is fail-closed; the native Bookings verdict remains authoritative.';
            } elseif ( null === ( $product['shared_resource_quantity'] ?? null ) ) {
                $warnings[] = 'WooCommerce Bookings 3.10.0 resource product detected, but shared resource capacity state cannot be read safely. Capacity attribution is fail-closed.';
            }
        }
        if ( isset( $evidence['runtime']['php_default_timezone'] ) && 'UTC' !== (string) $evidence['runtime']['php_default_timezone'] ) {
            $warnings[] = 'PHP default timezone is not UTC. WooCommerce Bookings relies on WordPress legacy local timestamps, so exact attribution is fail-closed.';
        }
        if ( ! empty( $evidence['runtime']['filters']['posted_data'] ) ) {
            $warnings[] = 'woocommerce_booking_form_get_posted_data is modified by another callback. Customer-submitted booking data may differ from this direct diagnostic query.';
        }
        if ( ! empty( $evidence['runtime']['filters']['available_blocks'] ) ) {
            $warnings[] = 'wc_bookings_product_get_available_blocks is modified by another callback. Customer-visible slot generation may differ from the direct native verdict used by this diagnostic.';
        }
        if ( isset( $product['runtime_class'] ) && 'WC_Product_Booking' !== $product['runtime_class'] ) {
            $warnings[] = 'Product class is outside the guaranteed exact V1 scope: ' . (string) $product['runtime_class'];
        }
        if ( isset( $product['duration_type'] ) && 'fixed' !== $product['duration_type'] ) {
            $warnings[] = 'Unsupported V1 duration type: ' . (string) $product['duration_type'];
        }
        if ( ! empty( $product['has_resources'] ) && 'automatic' === ( $product['resource_assignment'] ?? null ) ) {
            $warnings[] = 'Automatic resource assignment is outside the guaranteed exact V1 scope.';
        }
        if ( ! empty( $product['has_person_types'] ) ) {
            $warnings[] = 'Person types require per-type quantities and are outside the current SlotQuery contract.';
        }

        $authoritative_available = $core['available'] ?? null;
        $authoritative_source    = $core['source'] ?? null;
        if ( ! empty( $validation['supported'] ) && null !== ( $validation['bookable'] ?? null ) ) {
            $authoritative_available = (bool) $validation['bookable'];
            $authoritative_source    = 'WC_Product_Booking::is_bookable';
        }

        // is_bookable() is the end-to-end booking validator validated for Bookings 3.9.0/3.10.0.
        // A non-generic WP_Error is already an exact core explanation and is returned
        // before the lower-level slot engine is reached.
        if (
            ! empty( $validation['supported'] ) &&
            false === ( $validation['bookable'] ?? null ) &&
            empty( $validation['generic_unavailable'] )
        ) {
            // get_blocks_availability() can return a specific WP_Error (for example
            // remaining capacity), and is_bookable() propagates it unchanged. When
            // our native capacity probe observed the same error, keep the richer
            // booking-level capacity evidence instead of misclassifying it as an
            // earlier form-validation blocker.
            $validation_error = isset( $validation['error'] ) ? (string) $validation['error'] : '';
            $capacity_error   = isset( $capacity['native_error'] ) ? (string) $capacity['native_error'] : '';
            if ( ! empty( $capacity['blocked'] ) && '' !== $validation_error && $validation_error === $capacity_error ) {
                $causes[] = self::capacity_cause( $capacity );
            } else {
                $causes[] = array(
                    'code'      => 'native_validation_blocker',
                    'certainty' => 'exact',
                    'message'   => $validation['error'] ?? null,
                    'error_code'=> $validation['code'] ?? null,
                    'source'    => 'WC_Product_Booking::is_bookable',
                );
            }
        } else {
            // If the native validator reached the generic "selected block" failure,
            // WooCommerce Bookings checks availability rules before capacity.
            if ( false === ( $rules['rules_verdict'] ?? null ) ) {
                if ( ! empty( $rules['exact'] ) ) {
                    $winner = $rules['winning_rule'] ?? null;
                    if ( null !== $winner ) {
                        $causes[] = array(
                            'code'             => 'winning_availability_rule',
                            'certainty'        => 'exact',
                            'winning_rule'     => $winner,
                            'segments'         => $rules['segments'] ?? array(),
                            'source'           => 'WC_Product_Booking rule engine via one-rule native probes',
                        );
                    } else {
                        $causes[] = array(
                            'code'                 => 'default_availability_blocks',
                            'certainty'            => 'exact',
                            'default_availability' => $rules['default_availability'] ?? null,
                            'source'               => 'WC_Product_Booking::get_default_availability',
                        );
                    }
                } else {
                    $causes[] = array(
                        'code'      => 'availability_rules_block_interval',
                        'certainty' => 'candidate',
                        'reason'    => $rules['reason'] ?? 'Exact rule attribution is unavailable for this configuration.',
                    );
                }

                if ( ! empty( $capacity['blocked'] ) ) {
                    $secondary[] = self::capacity_cause( $capacity );
                }
            } elseif ( ! empty( $capacity['blocked'] ) ) {
                if ( 'no_native_block_generated' === ( $capacity['code'] ?? null ) ) {
                    $causes[] = array(
                        'code'      => 'native_block_not_generated',
                        'certainty' => 'candidate',
                        'message'   => $capacity['reason'] ?? 'WooCommerce Bookings did not generate the requested start as a native booking block.',
                        'source'    => 'WC_Product_Booking::get_blocks_in_range',
                    );
                } else {
                    $causes[] = self::capacity_cause( $capacity );
                }
            }
        }

        if ( false === $authoritative_available && empty( $causes ) ) {
            $warnings[] = 'WooCommerce Bookings reports unavailable, but the spike did not isolate a supported deterministic blocker.';
        }
        if ( true === $authoritative_available && ! empty( $causes ) ) {
            $warnings[] = 'Consistency discrepancy: the end-to-end native validator reports available while an explanation detector found a blocker.';
        }

        // A compatibility/safety warning means the report must fail closed as a
        // whole. Also downgrade individual cause certainty so programmatic
        // consumers cannot accidentally treat a locally exact detector as a
        // guaranteed V1 attribution when the surrounding configuration is unsafe.
        if ( ! empty( $warnings ) ) {
            $causes    = self::downgrade_causes( $causes );
            $secondary = self::downgrade_causes( $secondary );
        }

        $attribution = self::attribution_level( $authoritative_available, $causes, $warnings );
        $availability_evidence = self::availability_evidence( $authoritative_available, $rules, $capacity, $warnings );

        return array(
            'authoritative_available' => $authoritative_available,
            'authoritative_source'    => $authoritative_source,
            'attribution_level'       => $attribution,
            'exact_attribution_safe'  => 'exact' === $attribution,
            'confidence'              => self::confidence( $authoritative_available, $attribution, $warnings ),
            'causes'                  => $causes,
            'secondary_blockers'      => $secondary,
            'availability_evidence'   => $availability_evidence,
            'warnings'                => $warnings,
            'safe_claim'              => self::safe_claim( $authoritative_available, $attribution, $causes, $warnings ),
        );
    }

    /** @return array<string,mixed> */
    private static function capacity_cause( array $capacity ): array {
        return array(
            'code'           => 'insufficient_capacity',
            'certainty'      => ! empty( $capacity['exact'] ) ? 'exact' : 'candidate',
            'capacity'       => $capacity['capacity'] ?? null,
            'remaining'      => $capacity['remaining'] ?? null,
            'requested'      => $capacity['requested'] ?? null,
            'critical_block' => $capacity['critical_block'] ?? null,
            'native_error'   => $capacity['native_error'] ?? null,
            'parity'         => $capacity['parity'] ?? false,
            'buffer_minutes' => $capacity['buffer_minutes'] ?? null,
            'adjacent_buffer'=> $capacity['adjacent_buffer'] ?? null,
            'source'         => 'WC_Product_Booking capacity APIs with parity check against get_blocks_availability()',
        );
    }

    /** @return array<int,array<string,mixed>> */
    private static function availability_evidence( $available, array $rules, array $capacity, array $warnings ): array {
        if ( true !== $available || ! empty( $warnings ) ) {
            return array();
        }

        $evidence = array();
        if ( true === ( $rules['rules_verdict'] ?? null ) && ! empty( $rules['exact'] ) ) {
            $winner = $rules['winning_rule'] ?? null;
            if ( is_array( $winner ) && true === ( $winner['value'] ?? null ) ) {
                $evidence[] = array(
                    'code'         => 'winning_availability_rule_allows',
                    'winning_rule' => $winner,
                );
            } elseif ( true === ( $rules['default_availability'] ?? null ) ) {
                $evidence[] = array(
                    'code' => 'default_availability_allows',
                );
            }
        }

        if ( empty( $capacity['blocked'] ) && ! empty( $capacity['exact'] ) && is_numeric( $capacity['remaining'] ?? null ) ) {
            $evidence[] = array(
                'code'      => 'sufficient_capacity',
                'capacity'  => $capacity['capacity'] ?? null,
                'remaining' => $capacity['remaining'] ?? null,
                'requested' => $capacity['requested'] ?? null,
                'parity'    => $capacity['parity'] ?? false,
            );
        }

        return $evidence;
    }

    /** @param array<int,array<string,mixed>> $causes @return array<int,array<string,mixed>> */
    private static function downgrade_causes( array $causes ): array {
        foreach ( $causes as $index => $cause ) {
            if ( is_array( $cause ) && 'exact' === ( $cause['certainty'] ?? null ) ) {
                $causes[ $index ]['certainty'] = 'candidate';
            }
        }
        return $causes;
    }

    private static function attribution_level( $available, array $causes, array $warnings ): string {
        if ( null === $available || ! empty( $warnings ) ) {
            return 'unknown';
        }
        if ( true === $available ) {
            return empty( $causes ) ? 'exact' : 'unknown';
        }
        if ( empty( $causes ) ) {
            return 'unknown';
        }
        foreach ( $causes as $cause ) {
            if ( 'exact' !== ( $cause['certainty'] ?? null ) ) {
                return 'partial';
            }
        }
        return 'exact';
    }

    private static function confidence( $available, string $attribution, array $warnings ): string {
        if ( null === $available || ! empty( $warnings ) ) {
            return 'unknown';
        }
        return 'exact' === $attribution ? 'high' : ( 'partial' === $attribution ? 'medium' : 'unknown' );
    }

    private static function safe_claim( $available, string $attribution, array $causes, array $warnings ): string {
        if ( null === $available ) {
            return 'Authoritative WooCommerce Bookings verdict is unavailable.';
        }
        if ( ! empty( $warnings ) ) {
            return 'WooCommerce Bookings verdict was obtained, but exact attribution is not safe for this configuration.';
        }
        if ( false === $available && 'exact' === $attribution ) {
            return 'WooCommerce Bookings reports unavailable and the spike isolated the first concrete blocking condition with native evidence.';
        }
        if ( false === $available && 'partial' === $attribution ) {
            return 'WooCommerce Bookings reports unavailable and useful blocking evidence was found, but exact attribution is incomplete.';
        }
        if ( false === $available ) {
            return 'WooCommerce Bookings reports unavailable, but the exact cause is not safely attributable.';
        }
        if ( true === $available && empty( $causes ) ) {
            return 'WooCommerce Bookings reports available and no blocking condition was found.';
        }
        return 'WooCommerce Bookings verdict was obtained, but the explanation is not safe to present as exact.';
    }
}
