<?php
/**
 * Gzip decoding with request-independent DEFLATE checkpoints.
 *
 * @package MainWP\Child
 */

namespace MainWP\Child;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Decodes stored, fixed and dynamic blocks without retaining native stream state. */
class MainWP_Child_Backup_Gzip_Decoder {
    /**
     * Seekable artifact input.
     *
     * @var resource|null
     */
    private $source;
    /**
     * Durable decoder fields.
     *
     * @var array
     */
    private $state;
    /**
     * Bounded compressed read buffer.
     *
     * @var string
     */
    private $input = '';
    /**
     * Next byte in the request read buffer.
     *
     * @var int
     */
    private $input_index = 0;
    /**
     * Decoded bytes awaiting persistence.
     *
     * @var string
     */
    private $output = '';
    /**
     * Request-local literal lookup.
     *
     * @var array|null
     */
    private $literal_table;
    /**
     * Request-local distance lookup.
     *
     * @var array|null
     */
    private $distance_table;
    /**
     * Output persistence callback.
     *
     * @var callable
     */
    private $callback;
    /**
     * CRC polynomial lookup.
     *
     * @var array|null
     */
    private static $crc_table;

    /**
     * Open the immutable artifact at its committed decoder position.
     *
     * @throws \RuntimeException Invalid checkpoint or unreadable input.
     * @param string $path Immutable gzip artifact.
     * @param array  $state Checkpoint returned after a successful output flush.
     */
    public function __construct( $path, $state = array() ) {
        $this->state = empty( $state ) ? array(
            'offset'      => 0,
            'bits'        => 0,
            'bit_count'   => 0,
            'phase'       => 'header',
            'total'       => 0,
            'dictionary'  => '',
            'crc'         => 0,
            'member_size' => 0,
            'header'      => '',
            'header_crc'  => 0xFFFFFFFF,
            'flags'       => 0,
        ) : $state;
        foreach ( array( 'offset', 'bits', 'bit_count', 'total', 'crc', 'member_size' ) as $key ) {
            if ( ! isset( $this->state[ $key ] ) || ! is_int( $this->state[ $key ] ) || $this->state[ $key ] < 0 ) {
                throw new \RuntimeException( 'Invalid gzip preparation checkpoint.' );
            }
        }
        if ( ! isset( $this->state['dictionary'], $this->state['phase'], $this->state['header'], $this->state['header_crc'], $this->state['flags'] ) || ! is_string( $this->state['dictionary'] ) || strlen( $this->state['dictionary'] ) > 65536 || ( strlen( $this->state['dictionary'] ) % 2 || ( 0 !== preg_match( '/[^0-9a-f]/i', $this->state['dictionary'] ) ) ) ) {
            throw new \RuntimeException( 'Invalid gzip preparation checkpoint.' );
        }
        $dictionary = hex2bin( $this->state['dictionary'] );
        if ( false === $dictionary || strlen( $dictionary ) > 32768 || $this->state['bit_count'] > 31 ) {
            throw new \RuntimeException( 'Invalid gzip preparation checkpoint.' );
        }
        $this->state['dictionary'] = $dictionary;
        $this->source              = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- immutable artifact needs seekable input; failures throw below.
        if ( false === $this->source ) {
            throw new \RuntimeException( 'Could not read compressed archive.' );
        }
        if ( 0 !== fseek( $this->source, $this->state['offset'] ) ) {
            fclose( $this->source ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the paired native handle.
            $this->source = null;
            throw new \RuntimeException( 'Could not read compressed archive.' );
        }
    }

    /** Release the request input handle. */
    public function __destruct() {
        if ( is_resource( $this->source ) ) {
            fclose( $this->source ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- closes the paired native handle.
        }
    }

    /**
     * Decode until the deadline or output allowance is spent.
     *
     * @throws \RuntimeException Malformed or truncated input.
     * @param float    $deadline Absolute slice deadline.
     * @param callable $output Receives decoded chunks; throws if persistence fails.
     * @param int      $max_output Maximum decoded bytes in this slice, plus at most one 4 KiB operation.
     * @return array Completion flag and JSON-safe checkpoint.
     */
    public function read_slice( $deadline, $output, $max_output = 67108864 ) {
        $this->callback = $output;
        $iterations     = 0;
        $started_output = $this->state['total'];
        while ( 'done' !== $this->state['phase'] ) {
            if ( $this->state['total'] - $started_output + strlen( $this->output ) >= $max_output || ( 0 === ( $iterations++ & 255 ) && microtime( true ) >= $deadline ) ) {
                break;
            }
            switch ( $this->state['phase'] ) {
                case 'header':
                case 'extra_length':
                case 'extra':
                case 'name':
                case 'comment':
                case 'header_crc':
                    $this->read_header();
                    break;
                case 'block':
                    $this->start_block();
                    break;
                case 'stored':
                    $this->read_stored();
                    break;
                case 'symbols':
                    $this->read_symbol();
                    break;
                case 'footer':
                    $this->read_footer();
                    break;
                default:
                    throw new \RuntimeException( 'Invalid gzip preparation phase.' );
            }
            if ( strlen( $this->output ) >= 65536 ) {
                $this->flush_output();
            }
        }
        $this->flush_output();
        $state               = $this->state;
        $state['dictionary'] = bin2hex( $state['dictionary'] );
        return array(
            'done'  => 'done' === $state['phase'],
            'state' => $state,
        );
    }

    /**
     * Read one compressed byte without retaining the read buffer in the checkpoint.
     *
     * @return int
     * @throws \RuntimeException Truncated input.
     */
    private function byte() {
        if ( $this->input_index >= strlen( $this->input ) ) {
            $this->input       = @fread( $this->source, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- bounded native read; failures throw below.
            $this->input_index = 0;
            if ( false === $this->input || '' === $this->input ) {
                throw new \RuntimeException( 'The compressed archive is truncated.' );
            }
        }
        ++$this->state['offset'];
        return ord( $this->input[ $this->input_index++ ] );
    }

    /**
     * Consume low-order DEFLATE bits.
     *
     * @param int $count Bit count, from zero through sixteen.
     * @return int
     */
    private function bits( $count ) {
        while ( $this->state['bit_count'] < $count ) {
            $this->state['bits']      |= $this->byte() << $this->state['bit_count'];
            $this->state['bit_count'] += 8;
        }
        $value                     = $this->state['bits'] & ( ( 1 << $count ) - 1 );
        $this->state['bits']     >>= $count;
        $this->state['bit_count'] -= $count;
        return $value;
    }

    /**
     * Discard padding up to the next byte boundary.
     *
     * @return void
     */
    private function align() {
        $this->bits( $this->state['bit_count'] & 7 );
    }

    /**
     * Update an unfinalized CRC with one header byte.
     *
     * @param int $crc Unfinalized CRC.
     * @param int $byte Header byte.
     * @return int
     */
    private static function crc_byte( $crc, $byte ) {
        if ( null === self::$crc_table ) {
            self::$crc_table = array();
            for ( $i = 0;
            $i < 256;
            ++$i ) {
                $value = $i;
                for ( $bit = 0;
                $bit < 8;
                ++$bit ) {
                    $value = ( $value >> 1 ) ^ ( ( $value & 1 ) ? 0xEDB88320 : 0 );
                }
                self::$crc_table[ $i ] = $value;
            }
        }
        return ( $crc >> 8 ) ^ self::$crc_table[ ( $crc ^ $byte ) & 255 ];
    }

    /**
     * Read a header byte and include it in the optional header checksum.
     *
     * @return int
     */
    private function header_byte() {
        $byte                      = $this->bits( 8 );
        $this->state['header_crc'] = self::crc_byte( $this->state['header_crc'], $byte );
        return $byte;
    }

    /**
     * Choose the next optional gzip header field.
     *
     * @return void
     */
    private function next_header_field() {
        if ( $this->state['flags'] & 4 ) {
            $this->state['flags'] &= ~4;
            $this->state['phase']  = 'extra_length';
        } elseif ( $this->state['flags'] & 8 ) {
            $this->state['flags'] &= ~8;
            $this->state['phase']  = 'name';
        } elseif ( $this->state['flags'] & 16 ) {
            $this->state['flags'] &= ~16;
            $this->state['phase']  = 'comment';
        } elseif ( $this->state['flags'] & 2 ) {
            $this->state['flags'] &= ~2;
            $this->state['phase']  = 'header_crc';
        } else {
            $this->state['phase'] = 'block';
        }
    }

    /**
     * Advance the resumable gzip header parser.
     *
     * @return void
     * @throws \RuntimeException Invalid gzip header or header checksum.
     */
    private function read_header() {
        switch ( $this->state['phase'] ) {
            case 'header':
                // A deadline can split a member header; its binary bytes must survive JSON.
                $this->state['header'] .= bin2hex( chr( $this->header_byte() ) );
                if ( 20 === strlen( $this->state['header'] ) ) {
                    $header = hex2bin( $this->state['header'] );
                    if ( "\x1f\x8b\x08" !== substr( $header, 0, 3 ) || ( ord( $header[3] ) & 224 ) ) {
                        throw new \RuntimeException( 'The compressed archive has an invalid gzip header.' );
                    }
                    $this->state['flags']  = ord( $header[3] );
                    $this->state['header'] = '';
                    $this->next_header_field();
                }
                break;
            case 'extra_length':
                $this->state['extra'] = $this->header_byte() | ( $this->header_byte() << 8 );
                $this->state['phase'] = 'extra';
                break;
            case 'extra':
                if ( $this->state['extra'] > 0 ) {
                    $this->header_byte();
                    --$this->state['extra'];
                } else {
                    unset( $this->state['extra'] );
                    $this->next_header_field();
                }
                break;
            case 'name':
            case 'comment':
                if ( 0 === $this->header_byte() ) {
                    $this->next_header_field();
                }
                break;
            case 'header_crc':
                if ( ( ( $this->state['header_crc'] ^ 0xFFFFFFFF ) & 65535 ) !== ( $this->bits( 8 ) | ( $this->bits( 8 ) << 8 ) ) ) {
                    throw new \RuntimeException( 'The compressed archive has an invalid gzip header checksum.' );
                }
                $this->state['phase'] = 'block';
                break;
        }
    }

    /**
     * Read the next DEFLATE block header and bounded Huffman description.
     *
     * @return void
     * @throws \RuntimeException Invalid block header.
     */
    private function start_block() {
        $this->state['final'] = $this->bits( 1 );
        $type                 = $this->bits( 2 );
        if ( 0 === $type ) {
            $this->align();
            $length = $this->bits( 16 );
            if ( ( $length ^ 65535 ) !== $this->bits( 16 ) ) {
                throw new \RuntimeException( 'The compressed archive has an invalid stored block.' );
            }
            $this->state['stored'] = $length;
            $this->state['phase']  = 'stored';
            return;
        }
        if ( 1 === $type ) {
            $literal  = array_merge( array_fill( 0, 144, 8 ), array_fill( 0, 112, 9 ), array_fill( 0, 24, 7 ), array_fill( 0, 8, 8 ) );
            $distance = array_fill( 0, 32, 5 );
        } elseif ( 2 === $type ) {
            list( $literal, $distance ) = $this->dynamic_lengths();
        } else {
            throw new \RuntimeException( 'The compressed archive has an invalid DEFLATE block.' );
        }
        $this->state['literal']  = $literal;
        $this->state['distance'] = $distance;
        $this->literal_table     = $this->table( $literal );
        $this->distance_table    = $this->table( $distance );
        $this->state['phase']    = 'symbols';
    }

    /**
     * Build a bounded canonical Huffman lookup.
     *
     * @param array $lengths Code lengths indexed by symbol.
     * @param bool  $code_lengths Whether this is the complete code-length alphabet.
     * @return array
     * @throws \RuntimeException Invalid or incomplete tree.
     */
    private function table( $lengths, $code_lengths = false ) {
        $counts = array_fill( 0, 16, 0 );
        foreach ( $lengths as $length ) {
            if ( ! is_int( $length ) || $length < 0 || $length > 15 ) {
                throw new \RuntimeException( 'The compressed archive has an invalid Huffman tree.' );
            }
            ++$counts[ $length ];
        }
        $code = 0;
        $next = array( 0 );
        $left = 1;
        for ( $length = 1;
        $length <= 15;
        ++$length ) {
            $left = ( $left << 1 ) - $counts[ $length ];
            if ( $left < 0 ) {
                throw new \RuntimeException( 'The compressed archive has an oversubscribed Huffman tree.' );
            }
            $code            = ( $code + ( 1 === $length ? 0 : $counts[ $length - 1 ] ) ) << 1;
            $next[ $length ] = $code;
        }
        $maximum = max( $lengths );
        if ( $left > 0 && ( $code_lengths || ( $maximum > 0 && 1 !== $maximum ) ) ) {
            throw new \RuntimeException( 'The compressed archive has an incomplete Huffman tree.' );
        }
        $table = array_fill( 0, 1 << $maximum, -1 );
        foreach ( $lengths as $symbol => $length ) {
            if ( 0 === $length ) {
                continue;
            }
            $value   = $next[ $length ]++;
            $reverse = 0;
            for ( $bit = 0;
            $bit < $length;
            ++$bit ) {
                $reverse = ( $reverse << 1 ) | ( ( $value >> $bit ) & 1 );
            }
            for ( $index = $reverse;
            $index < ( 1 << $maximum );
            $index += 1 << $length ) {
                $table[ $index ] = ( $symbol << 4 ) | $length;
            }
        }
        return array(
            'bits'    => $maximum,
            'entries' => $table,
        );
    }

    /**
     * Consume one symbol from a canonical lookup.
     *
     * @param array $table Lookup entries and maximum bit width.
     * @return int
     * @throws \RuntimeException Invalid Huffman code.
     */
    private function symbol( $table ) {
        $count = $table['bits'];
        while ( $this->state['bit_count'] < $count ) {
            $this->state['bits']      |= $this->byte() << $this->state['bit_count'];
            $this->state['bit_count'] += 8;
        }
        $code = $table['entries'][ $this->state['bits'] & ( ( 1 << $count ) - 1 ) ];
        if ( $code < 0 ) {
            throw new \RuntimeException( 'The compressed archive has an invalid Huffman code.' );
        }
        $length                    = $code & 15;
        $this->state['bits']     >>= $length;
        $this->state['bit_count'] -= $length;
        return $code >> 4;
    }

    /**
     * Read a bounded dynamic literal and distance description.
     *
     * @return array
     * @throws \RuntimeException Invalid dynamic Huffman description.
     */
    private function dynamic_lengths() {
        $literal_count  = $this->bits( 5 ) + 257;
        $distance_count = $this->bits( 5 ) + 1;
        $code_count     = $this->bits( 4 ) + 4;
        if ( $literal_count > 286 || $distance_count > 32 ) {
            throw new \RuntimeException( 'The compressed archive has invalid dynamic code counts.' );
        }
        $order   = array( 16, 17, 18, 0, 8, 7, 9, 6, 10, 5, 11, 4, 12, 3, 13, 2, 14, 1, 15 );
        $lengths = array_fill( 0, 19, 0 );
        for ( $i = 0;
        $i < $code_count;
        ++$i ) {
            $lengths[ $order[ $i ] ] = $this->bits( 3 );
        }
        $table   = $this->table( $lengths, true );
        $lengths = array();
        $count   = $literal_count + $distance_count;
        while ( true ) {
            if ( count( $lengths ) >= $count ) {
                break;
            }
            $symbol = $this->symbol( $table );
            if ( $symbol < 16 ) {
                $lengths[] = $symbol;
                continue;
            }
            if ( 16 === $symbol ) {
                if ( empty( $lengths ) ) {
                    throw new \RuntimeException( 'Invalid repeated Huffman length.' );
                }
                $repeat = 3 + $this->bits( 2 );
                $value  = $lengths[ count( $lengths ) - 1 ];
            } elseif ( 17 === $symbol ) {
                $repeat = 3 + $this->bits( 3 );
                $value  = 0;
            } else {
                $repeat = 11 + $this->bits( 7 );
                $value  = 0;
            }
            if ( count( $lengths ) + $repeat > $count ) {
                throw new \RuntimeException( 'Invalid repeated Huffman length.' );
            }
            for ( $i = 0;
            $i < $repeat;
            ++$i ) {
                $lengths[] = $value;
            }
        }
        if ( 0 === $lengths[256] ) {
            throw new \RuntimeException( 'Missing DEFLATE end code.' );
        }
        return array( array_slice( $lengths, 0, $literal_count ), array_slice( $lengths, $literal_count ) );
    }

    /**
     * Copy at most four KiB from a stored block.
     *
     * @return void
     * @throws \RuntimeException Truncated input.
     */
    private function read_stored() {
        $length    = min( 4096, $this->state['stored'] );
        $remaining = $length;
        while ( $remaining > 0 && $this->state['bit_count'] >= 8 ) {
            $this->output .= chr( $this->bits( 8 ) );
            --$remaining;
        }
        while ( $remaining > 0 ) {
            if ( $this->input_index >= strlen( $this->input ) ) {
                $this->input       = @fread( $this->source, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- bounded native read; failures throw below.
                $this->input_index = 0;
                if ( false === $this->input || '' === $this->input ) {
                    throw new \RuntimeException( 'The compressed archive is truncated.' );
                }
            }
            $copy                   = min( $remaining, strlen( $this->input ) - $this->input_index );
            $this->output          .= substr( $this->input, $this->input_index, $copy );
            $this->input_index     += $copy;
            $this->state['offset'] += $copy;
            $remaining             -= $copy;
        }
        $this->state['stored'] -= $length;
        if ( 0 === $this->state['stored'] ) {
            $this->end_block();
        }
    }

    /**
     * Decode one literal or complete backward match.
     *
     * @return void
     * @throws \RuntimeException Invalid length or backward distance.
     */
    private function read_symbol() {
        if ( null === $this->literal_table ) {
            $this->literal_table  = $this->table( $this->state['literal'] );
            $this->distance_table = $this->table( $this->state['distance'] );
        }
        $symbol = $this->symbol( $this->literal_table );
        if ( $symbol < 256 ) {
            $this->output .= chr( $symbol );
            return;
        }
        if ( 256 === $symbol ) {
            $this->end_block();
            return;
        }
        if ( $symbol > 285 ) {
            throw new \RuntimeException( 'Invalid DEFLATE length code.' );
        }
        $length_base = array( 3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 15, 17, 19, 23, 27, 31, 35, 43, 51, 59, 67, 83, 99, 115, 131, 163, 195, 227, 258 );
        $length_bits = array( 0, 0, 0, 0, 0, 0, 0, 0, 1, 1, 1, 1, 2, 2, 2, 2, 3, 3, 3, 3, 4, 4, 4, 4, 5, 5, 5, 5, 0 );
        $index       = $symbol - 257;
        $length      = $length_base[ $index ] + $this->bits( $length_bits[ $index ] );
        $symbol      = $this->symbol( $this->distance_table );
        if ( $symbol > 29 ) {
            throw new \RuntimeException( 'Invalid DEFLATE distance code.' );
        }
        $distance_base = array( 1, 2, 3, 4, 5, 7, 9, 13, 17, 25, 33, 49, 65, 97, 129, 193, 257, 385, 513, 769, 1025, 1537, 2049, 3073, 4097, 6145, 8193, 12289, 16385, 24577 );
        $extra         = $symbol < 4 ? 0 : ( $symbol >> 1 ) - 1;
        $distance      = $distance_base[ $symbol ] + $this->bits( $extra );
        $output_length = strlen( $this->output );
        if ( $distance > strlen( $this->state['dictionary'] ) + $output_length ) {
            throw new \RuntimeException( 'Invalid DEFLATE backward distance.' );
        }
        if ( $distance <= $output_length ) {
            $bytes = substr( $this->output, -$distance, min( $length, $distance ) );
        } else {
            $from_dictionary = $distance - $output_length;
            $bytes           = substr( $this->state['dictionary'], -$from_dictionary, min( $length, $from_dictionary ) );
            if ( strlen( $bytes ) < min( $length, $distance ) ) {
                $bytes .= substr( $this->output, 0, min( $length, $distance ) - strlen( $bytes ) );
            }
        }
        if ( strlen( $bytes ) < $length ) {
            $bytes = substr( str_repeat( $bytes, (int) ceil( $length / strlen( $bytes ) ) ), 0, $length );
        }
        $this->output .= $bytes;
    }

    /**
     * Select the following block or member trailer.
     *
     * @return void
     */
    private function end_block() {
        $this->state['phase'] = $this->state['final'] ? 'footer' : 'block';
        $this->literal_table  = null;
        $this->distance_table = null;
        unset( $this->state['literal'], $this->state['distance'], $this->state['stored'] );
    }

    /**
     * Apply a GF(2) CRC operator.
     *
     * @param array $matrix Operator columns.
     * @param int   $vector CRC vector.
     * @return int
     */
    private static function matrix_times( $matrix, $vector ) {
        $sum   = 0;
        $index = 0;
        while ( $vector ) {
            if ( $vector & 1 ) {
                $sum ^= $matrix[ $index ];
            }
            $vector >>= 1;
            ++$index;
        }
        return $sum;
    }

    /**
     * Square a GF(2) CRC operator.
     *
     * @param array $matrix Operator columns.
     * @return array
     */
    private static function matrix_square( $matrix ) {
        $square = array();
        for ( $i = 0; $i < 32; ++$i ) {
            $square[ $i ] = self::matrix_times( $matrix, $matrix[ $i ] );
        }
        return $square;
    }

    /**
     * Combine finalized CRCs without retaining a native hash context.
     *
     * @param int $first Prior output CRC.
     * @param int $second New chunk CRC.
     * @param int $length New chunk byte length.
     * @return int
     */
    private static function combine_crc( $first, $second, $length ) {
        $odd = array( 0xEDB88320 );
        $row = 1;
        for ( $i = 1; $i < 32; ++$i ) {
            $odd[ $i ] = $row;
            $row     <<= 1;
        }
        $even = self::matrix_square( $odd );
        $odd  = self::matrix_square( $even );
        do {
            $even = self::matrix_square( $odd );
            if ( $length & 1 ) {
                $first = self::matrix_times( $even, $first );
            }
            $length >>= 1;
            if ( 0 === $length ) {
                break;
            }
            $odd = self::matrix_square( $even );
            if ( $length & 1 ) {
                $first = self::matrix_times( $odd, $first );
            }
            $length >>= 1;
        } while ( $length );
        return $first ^ $second;
    }

    /**
     * Persist pending bytes before advancing their durable checksum and history.
     *
     * @return void
     */
    private function flush_output() {
        if ( '' === $this->output ) {
            return;
        }
        call_user_func( $this->callback, $this->output );
        $length                     = strlen( $this->output );
        $this->state['crc']         = self::combine_crc( $this->state['crc'], crc32( $this->output ), $length );
        $this->state['member_size'] = ( $this->state['member_size'] + $length ) & 0xFFFFFFFF;
        $this->state['total']      += $length;
        $this->state['dictionary']  = substr( $this->state['dictionary'] . $this->output, -32768 );
        $this->output               = '';
    }

    /**
     * Verify the full member before accepting another member or completion.
     *
     * @return void
     * @throws \RuntimeException Invalid gzip checksum or size.
     */
    private function read_footer() {
        $this->flush_output();
        $this->align();
        $crc  = $this->bits( 16 ) | ( $this->bits( 16 ) << 16 );
        $size = $this->bits( 16 ) | ( $this->bits( 16 ) << 16 );
        if ( $crc !== $this->state['crc'] || $size !== $this->state['member_size'] ) {
            throw new \RuntimeException( 'The compressed archive has an invalid gzip checksum or size.' );
        }
        $stat = fstat( $this->source );
        if ( $this->state['offset'] === $stat['size'] && 0 === $this->state['bit_count'] ) {
            $this->state['phase'] = 'done';
            return;
        }
        $this->state['phase']       = 'header';
        $this->state['header']      = '';
        $this->state['header_crc']  = 0xFFFFFFFF;
        $this->state['dictionary']  = '';
        $this->state['crc']         = 0;
        $this->state['member_size'] = 0;
    }
}
