<?php
namespace WCBAD\Core;

final class SlotQuery {
    public int $product_id;
    public int $resource_id;
    public int $persons;
    public string $start_input;
    public int $start;

    public function __construct( int $product_id, string $start, int $resource_id = 0, int $persons = 1 ) {
        if ( $product_id <= 0 ) {
            throw new \InvalidArgumentException( 'product_id must be a positive integer.' );
        }
        if ( $persons <= 0 ) {
            throw new \InvalidArgumentException( 'persons must be at least 1.' );
        }

        $this->product_id  = $product_id;
        $this->resource_id = max( 0, $resource_id );
        $this->persons     = $persons;
        $this->start_input = trim( $start );
        $this->start       = BookingClock::parse_local( $this->start_input );
    }
}
