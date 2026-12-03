<?php
/**
 * Checkpointed SHA-256 verification of immutable staged archives.
 *
 * @package MainWP\Child
 */

namespace MainWP\Child;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Verify a staged file before any archive entries are applied. */
class MainWP_Child_Backup_Archive_Verifier {
    /** SHA-256 round constants, defined by FIPS 180-4. @var int[] */
    private const ROUND_CONSTANTS = array(
        0x428a2f98,
        0x71374491,
        0xb5c0fbcf,
        0xe9b5dba5,
        0x3956c25b,
        0x59f111f1,
        0x923f82a4,
        0xab1c5ed5,
        0xd807aa98,
        0x12835b01,
        0x243185be,
        0x550c7dc3,
        0x72be5d74,
        0x80deb1fe,
        0x9bdc06a7,
        0xc19bf174,
        0xe49b69c1,
        0xefbe4786,
        0x0fc19dc6,
        0x240ca1cc,
        0x2de92c6f,
        0x4a7484aa,
        0x5cb0a9dc,
        0x76f988da,
        0x983e5152,
        0xa831c66d,
        0xb00327c8,
        0xbf597fc7,
        0xc6e00bf3,
        0xd5a79147,
        0x06ca6351,
        0x14292967,
        0x27b70a85,
        0x2e1b2138,
        0x4d2c6dfc,
        0x53380d13,
        0x650a7354,
        0x766a0abb,
        0x81c2c92e,
        0x92722c85,
        0xa2bfe8a1,
        0xa81a664b,
        0xc24b8b70,
        0xc76c51a3,
        0xd192e819,
        0xd6990624,
        0xf40e3585,
        0x106aa070,
        0x19a4c116,
        0x1e376c08,
        0x2748774c,
        0x34b0bcb5,
        0x391c0cb3,
        0x4ed8aa4a,
        0x5b9cca4f,
        0x682e6ff3,
        0x748f82ee,
        0x78a5636f,
        0x84c87814,
        0x8cc70208,
        0x90befffa,
        0xa4506ceb,
        0xbef9a3f7,
        0xc67178f2,
    );

    /**
     * Read at most the current allowance, resuming a private hash checkpoint.
     *
     * The task owns the staging file and must not modify it between calls.
     * Identity checks catch replacement and ordinary writes, not hostile writes
     * that deliberately preserve all filesystem metadata.
     *
     * @param string $path      Immutable staging file.
     * @param string $expected  Expected lowercase SHA-256.
     * @param array  $cursor    Private state from the previous call.
     * @param float  $deadline  Absolute work deadline.
     * @param int    $max_bytes Optional per-call input allowance.
     * @return array Completion, cursor and error.
     * @throws \RuntimeException Internal failures are converted to the returned error.
     */
    public function verify_slice( $path, $expected, $cursor, $deadline, $max_bytes = PHP_INT_MAX ) {
        $handle = null;
        try {
            if ( PHP_INT_SIZE < 8 || ! is_string( $path ) || ! is_string( $expected ) || ! preg_match( '/^[a-f0-9]{64}\z/', $expected )
                || ! is_array( $cursor ) || ! is_numeric( $deadline ) || ! is_finite( (float) $deadline ) || ! is_int( $max_bytes ) || $max_bytes < 1 || is_link( $path ) ) {
                throw new \RuntimeException( 'Invalid archive verification request.' );
            }
            $handle = @fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors.Discouraged -- bounded staged-file reads; failures are reported.
            if ( false === $handle ) {
                throw new \RuntimeException( 'Could not read archive for verification.' );
            }
            $identity = $this->identity( $path, $handle );
            if ( empty( $cursor ) ) {
                $cursor = array(
                    'path'     => $path,
                    'expected' => $expected,
                    'identity' => $identity,
                    'offset'   => 0,
                    'done'     => false,
                    'hash'     => $this->initial_hash(),
                );
            }
            $saved_identity = $cursor['identity'] ?? null;
            if ( is_array( $saved_identity ) && isset( $saved_identity['dev'] ) && is_int( $saved_identity['dev'] ) ) {
                // The same shared file can have a different device number on another client.
                $saved_identity['dev'] = $identity['dev'];
            }
            if ( ( $cursor['path'] ?? null ) !== $path || ( $cursor['expected'] ?? null ) !== $expected || $saved_identity !== $identity
                || ! is_int( $cursor['offset'] ?? null ) || $cursor['offset'] < 0 || $cursor['offset'] > $identity['size'] || ! is_bool( $cursor['done'] ?? null ) ) {
                throw new \RuntimeException( 'Archive changed or its verification checkpoint is invalid.' );
            }
            $cursor['identity'] = $identity;
            if ( $cursor['done'] ) {
                if ( $cursor['offset'] !== $identity['size'] || ( $cursor['digest'] ?? null ) !== $expected ) {
                    throw new \RuntimeException( 'Invalid completed archive verification.' );
                }
                return array(
                    'done'   => true,
                    'cursor' => $cursor,
                    'error'  => null,
                );
            }
            $hash = $this->restore_hash( $cursor['hash'] ?? null, $cursor['offset'] );
            if ( 0 === $cursor['offset'] && ! $hash instanceof \HashContext && empty( $cursor['native_attempted'] ) && microtime( true ) < $deadline - 0.05 ) {
                // Older PHP can still finish common files with native hashing in one bounded call.
                $hash                       = hash_init( 'sha256' );
                $cursor['native_attempted'] = true;
            }
            if ( 0 !== fseek( $handle, $cursor['offset'] ) ) {
                throw new \RuntimeException( 'Could not seek archive for verification.' );
            }
            $remaining = $max_bytes;
            while ( $cursor['offset'] < $identity['size'] && $remaining > 0 && microtime( true ) < $deadline - 0.05 ) {
                $length = min( $hash instanceof \HashContext ? 65536 : 4096, $remaining, $identity['size'] - $cursor['offset'] );
                $bytes  = fread( $handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- bounded staged-file read.
                if ( false === $bytes || '' === $bytes ) {
                    throw new \RuntimeException( 'Could not read archive for verification.' );
                }
                $length = strlen( $bytes );
                if ( $hash instanceof \HashContext ) {
                    hash_update( $hash, $bytes );
                } else {
                    $this->portable_update( $hash, $bytes );
                }
                $cursor['offset'] += $length;
                $remaining        -= $length;
                if ( $this->identity( $path, $handle ) !== $identity ) {
                    throw new \RuntimeException( 'Archive changed during verification.' );
                }
            }
            if ( $cursor['offset'] === $identity['size'] ) {
                $digest = $hash instanceof \HashContext ? hash_final( $hash ) : $this->portable_final( $hash, $cursor['offset'] );
                if ( ! hash_equals( $expected, $digest ) ) {
                    throw new \RuntimeException( 'Archive integrity check failed.' );
                }
                $cursor['done']   = true;
                $cursor['digest'] = $digest;
                unset( $cursor['hash'] );
            } elseif ( $hash instanceof \HashContext && ! method_exists( $hash, '__serialize' ) ) {
                // An unfinished native context cannot cross requests on PHP 7.4.
                // Switch once; later slices retain their portable compression state.
                $cursor['offset'] = 0;
                $cursor['hash']   = $this->initial_hash();
            } else {
                $cursor['hash'] = $this->save_hash( $hash );
            }
            return array(
                'done'   => $cursor['done'],
                'cursor' => $cursor,
                'error'  => null,
            );
        } catch ( \Throwable $e ) {
            return array(
                'done'   => false,
                'cursor' => array(),
                'error'  => $e->getMessage(),
            );
        } finally {
            if ( is_resource( $handle ) ) {
                fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- paired staged-file handle.
            }
        }
    }

    /**
     * Compare the open file with its current directory entry.
     *
     * @param string   $path   Staging path.
     * @param resource $handle Open source.
     * @return array Identity fields.
     * @throws \RuntimeException On replacement or inaccessible metadata.
     */
    private function identity( $path, $handle ) {
        clearstatcache( true, $path );
        $open = fstat( $handle );
        $file = @stat( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- metadata errors refuse verification.
        $keys = array( 'dev', 'ino', 'mode', 'size', 'mtime', 'ctime' );
        if ( false === $open || false === $file || ( $open['mode'] & 0170000 ) !== 0100000 || $open['size'] < 0 ) {
            throw new \RuntimeException( 'Could not inspect archive for verification.' );
        }
        $identity = array();
        foreach ( $keys as $key ) {
            if ( ! isset( $open[ $key ], $file[ $key ] ) || $open[ $key ] !== $file[ $key ] ) {
                throw new \RuntimeException( 'Archive changed during verification.' );
            }
            $identity[ $key ] = $open[ $key ];
        }
        return $identity;
    }

    /**
     * Initialize JSON-safe digest state.
     *
     * @return array Initial digest.
     */
    private function initial_hash() {
        $native = hash_init( 'sha256' );
        if ( method_exists( $native, '__serialize' ) ) {
            return $this->save_hash( $native );
        }
        return array(
            'kind'  => 'portable',
            'words' => array( 0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19 ),
            'tail'  => '',
        );
    }

    /**
     * Encode only the native digest's fixed binary buffer.
     *
     * @param \HashContext|array $hash Live digest.
     * @return array JSON-safe state.
     */
    private function save_hash( $hash ) {
        if ( ! $hash instanceof \HashContext ) {
            $hash['tail'] = bin2hex( $hash['tail'] );
            return $hash;
        }
        $state        = $hash->__serialize();
        $state[2][10] = bin2hex( $state[2][10] );
        return array(
            'kind'    => 'native',
            'runtime' => PHP_VERSION_ID,
            'state'   => $state,
        );
    }

    /**
     * Restore a SHA-256 context without deserializing arbitrary objects.
     *
     * @param array $saved  Private JSON state.
     * @param int   $offset Committed byte count.
     * @return \HashContext|array Live digest.
     * @throws \RuntimeException On invalid state or incompatible runtime.
     */
    private function restore_hash( $saved, $offset ) {
        if ( ! is_array( $saved ) ) {
            throw new \RuntimeException( 'Invalid archive hash checkpoint.' );
        }
        if ( 'portable' === ( $saved['kind'] ?? null ) ) {
            if ( ! is_array( $saved['words'] ?? null ) || array_keys( $saved['words'] ) !== range( 0, 7 ) || ! is_string( $saved['tail'] ?? null )
                || strlen( $saved['tail'] ) !== 2 * ( $offset % 64 ) || ( '' !== $saved['tail'] && 0 !== preg_match( '/[^a-f0-9]/i', $saved['tail'] ) ) ) {
                throw new \RuntimeException( 'Invalid portable archive hash checkpoint.' );
            }
            foreach ( $saved['words'] as $word ) {
                if ( ! is_int( $word ) || $word < 0 || $word > 0xFFFFFFFF ) {
                    throw new \RuntimeException( 'Invalid portable archive hash checkpoint.' );
                }
            }
            $saved['tail'] = hex2bin( $saved['tail'] );
            return $saved;
        }
        $state = $saved['state'] ?? null;
        if ( 'native' !== ( $saved['kind'] ?? null ) || ( $saved['runtime'] ?? null ) !== PHP_VERSION_ID || ! is_array( $state ) || array_keys( $state ) !== range( 0, 4 )
            || 'sha256' !== $state[0] || 0 !== $state[1] || 2 !== $state[3] || array() !== $state[4] || ! is_array( $state[2] ) || array_keys( $state[2] ) !== range( 0, 10 ) ) {
            throw new \RuntimeException( 'Invalid native archive hash checkpoint.' );
        }
        for ( $i = 0; $i < 10; ++$i ) {
            if ( ! is_int( $state[2][ $i ] ) || $state[2][ $i ] < -2147483648 || $state[2][ $i ] > 0xFFFFFFFF ) {
                throw new \RuntimeException( 'Invalid native archive hash checkpoint.' );
            }
        }
        if ( ! is_string( $state[2][10] ) || 128 !== strlen( $state[2][10] ) || 0 !== preg_match( '/[^a-f0-9]/i', $state[2][10] )
            || ( $state[2][8] & 0xFFFFFFFF ) !== ( ( $offset << 3 ) & 0xFFFFFFFF ) || ( $state[2][9] & 0xFFFFFFFF ) !== intdiv( $offset, 536870912 ) ) {
            throw new \RuntimeException( 'Invalid native archive hash checkpoint.' );
        }
        $state[2][10] = hex2bin( $state[2][10] );
        $native       = hash_init( 'sha256' );
        if ( ! method_exists( $native, '__unserialize' ) ) {
            throw new \RuntimeException( 'Archive hash checkpoint requires its original PHP runtime.' );
        }
        // PHP permits restoration only after the empty context has been finalized.
        hash_final( $native );
        $native->__unserialize( $state );
        return $native;
    }

    /**
     * Rotate a 32-bit SHA-256 word to the right.
     *
     * @param int $word Word.
     * @param int $bits Rotation count.
     * @return int Rotated word.
     */
    private static function rotate( $word, $bits ) {
        return ( ( $word >> $bits ) | ( $word << ( 32 - $bits ) ) ) & 0xFFFFFFFF;
    }

    /**
     * Feed complete blocks, retaining at most 63 bytes.
     *
     * @param array  $hash  Portable state, by reference.
     * @param string $bytes New input.
     */
    private function portable_update( &$hash, $bytes ) {
        $bytes  = $hash['tail'] . $bytes;
        $length = strlen( $bytes );
        $end    = $length - ( $length % 64 );
        for ( $offset = 0; $offset < $end; $offset += 64 ) {
            $words = array_values( unpack( 'N16', substr( $bytes, $offset, 64 ) ) );
            for ( $i = 16; $i < 64; ++$i ) {
                $a           = $words[ $i - 15 ];
                $b           = $words[ $i - 2 ];
                $small_a     = self::rotate( $a, 7 ) ^ self::rotate( $a, 18 ) ^ ( $a >> 3 );
                $small_b     = self::rotate( $b, 17 ) ^ self::rotate( $b, 19 ) ^ ( $b >> 10 );
                $words[ $i ] = ( $words[ $i - 16 ] + $small_a + $words[ $i - 7 ] + $small_b ) & 0xFFFFFFFF;
            }
            list( $a, $b, $c, $d, $e, $f, $g, $h ) = $hash['words'];
            for ( $i = 0; $i < 64; ++$i ) {
                $sum_e    = self::rotate( $e, 6 ) ^ self::rotate( $e, 11 ) ^ self::rotate( $e, 25 );
                $choose   = ( $e & $f ) ^ ( ( ~$e ) & $g );
                $first    = ( $h + $sum_e + $choose + self::ROUND_CONSTANTS[ $i ] + $words[ $i ] ) & 0xFFFFFFFF;
                $sum_a    = self::rotate( $a, 2 ) ^ self::rotate( $a, 13 ) ^ self::rotate( $a, 22 );
                $majority = ( $a & $b ) ^ ( $a & $c ) ^ ( $b & $c );
                $second   = ( $sum_a + $majority ) & 0xFFFFFFFF;
                $h        = $g;
                $g        = $f;
                $f        = $e;
                $e        = ( $d + $first ) & 0xFFFFFFFF;
                $d        = $c;
                $c        = $b;
                $b        = $a;
                $a        = ( $first + $second ) & 0xFFFFFFFF;
            }
            $round = array( $a, $b, $c, $d, $e, $f, $g, $h );
            foreach ( $round as $i => $word ) {
                $hash['words'][ $i ] = ( $hash['words'][ $i ] + $word ) & 0xFFFFFFFF;
            }
        }
        $hash['tail'] = substr( $bytes, $end );
    }

    /**
     * Pad a completed portable hash and encode its words.
     *
     * @param array $hash   Live portable state.
     * @param int   $length Original byte count.
     * @return string SHA-256 hex digest.
     */
    private function portable_final( $hash, $length ) {
        $padding = "\x80" . str_repeat( "\0", ( 55 - ( $length % 64 ) + 64 ) % 64 ) . pack( 'N2', intdiv( $length, 536870912 ), ( $length << 3 ) & 0xFFFFFFFF );
        $this->portable_update( $hash, $padding );
        $digest = '';
        foreach ( $hash['words'] as $word ) {
            $digest .= sprintf( '%08x', $word );
        }
        return $digest;
    }
}
