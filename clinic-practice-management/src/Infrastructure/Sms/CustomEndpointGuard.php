<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms;

/**
 * The address rules for the custom SMS connection (box B7).
 *
 * The box asks for three things and this class is where each one lives:
 *   1. "accepts https only" — `assert_safe()` rejects the other schemes;
 *   2. "refuses private or local addresses" — the host is resolved and each
 *      address it resolves to is checked, not just the literal string, so a
 *      public-looking name that points at 127.0.0.1 is refused;
 *   3. "including after redirects" — `assert_safe()` is called again on each
 *      hop by the caller, so a public host that redirects to an internal one is
 *      refused at the hop rather than after the fact.
 *
 * This is a separate class from the existing `SsrfGuard` on purpose: the older
 * guard still accepts http for the pre-existing generic provider, and changing
 * it would alter behaviour this task was not asked to change. The custom
 * connection gets the stricter rule the box asks for.
 */
final class CustomEndpointGuard {

    public const MAX_REDIRECTS = 3;

    /** Errors are raised as SmsSendException so the existing error path shows them in Persian. */
    public const ERR_NOT_HTTPS     = 'CLINIC_SMS_ENDPOINT_NOT_HTTPS';
    public const ERR_INVALID       = 'CLINIC_SMS_ENDPOINT_INVALID';
    public const ERR_UNRESOLVABLE  = 'CLINIC_SMS_ENDPOINT_UNRESOLVABLE';
    public const ERR_PRIVATE       = 'CLINIC_SSRF_BLOCKED';
    public const ERR_TOO_MANY_HOPS = 'CLINIC_SMS_TOO_MANY_REDIRECTS';

    /** Test seam: a fixed resolver, so a test can drive the DNS answer without the network. */
    private static ?\Closure $resolver = null;

    public static function set_resolver( ?\Closure $resolver ): void {
        self::$resolver = $resolver;
    }

    /**
     * Refuse anything that is not a public https endpoint.
     *
     * @throws SmsSendException
     */
    public static function assert_safe( string $url ): void {
        $parts = wp_parse_url( trim( $url ) );
        if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
            throw new SmsSendException( 'نشانی سرویس پیامک معتبر نیست.', false, self::ERR_INVALID );
        }

        if ( strtolower( (string) $parts['scheme'] ) !== 'https' ) {
            throw new SmsSendException( 'اتصال سفارشی فقط نشانی https می‌پذیرد.', false, self::ERR_NOT_HTTPS );
        }

        if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
            throw new SmsSendException( 'نشانی سرویس پیامک نباید نام کاربری یا رمز داشته باشد.', false, self::ERR_INVALID );
        }

        $host = strtolower( trim( (string) $parts['host'], '[]' ) );
        if ( $host === '' || $host === 'localhost' || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) ) {
            throw new SmsSendException( 'اتصال به نشانی داخلی یا محلی مجاز نیست.', false, self::ERR_PRIVATE );
        }

        $ips = self::addresses_for( $host );
        if ( $ips === [] ) {
            throw new SmsSendException( 'نشانی سرویس پیامک قابل شناسایی نیست.', false, self::ERR_UNRESOLVABLE );
        }

        foreach ( $ips as $ip ) {
            if ( ! self::is_public_ip( $ip ) ) {
                throw new SmsSendException( 'اتصال به نشانی داخلی یا خصوصی مجاز نیست.', false, self::ERR_PRIVATE );
            }
        }
    }

    /**
     * True when the address is a routable public one. Each range that is not
     * public — loopback, the RFC1918 private blocks, link-local, carrier NAT,
     * the reserved and documentation blocks, and their IPv6 counterparts — is
     * refused.
     */
    public static function is_public_ip( string $ip ): bool {
        $ip = trim( $ip, '[]' );

        if ( filter_var( $ip, FILTER_VALIDATE_IP ) === false ) {
            return false;
        }

        // PHP's own flags cover the private and reserved ranges for both families.
        $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        if ( filter_var( $ip, FILTER_VALIDATE_IP, $flags ) === false ) {
            return false;
        }

        $packed = inet_pton( $ip );
        if ( $packed === false ) {
            return false;
        }

        $blocked = [
            [ '0.0.0.0', 8 ],        // this network
            [ '10.0.0.0', 8 ],       // private
            [ '100.64.0.0', 10 ],    // carrier-grade NAT
            [ '127.0.0.0', 8 ],      // loopback
            [ '169.254.0.0', 16 ],   // link-local, incl. cloud metadata
            [ '172.16.0.0', 12 ],    // private
            [ '192.0.0.0', 24 ],     // IETF protocol assignments
            [ '192.168.0.0', 16 ],   // private
            [ '198.18.0.0', 15 ],    // benchmarking
            [ '224.0.0.0', 4 ],      // multicast
            [ '240.0.0.0', 4 ],      // reserved
        ];
        if ( strlen( $packed ) === 4 ) {
            foreach ( $blocked as [ $net, $bits ] ) {
                if ( self::in_subnet( $packed, $net, $bits ) ) {
                    return false;
                }
            }

            return true;
        }

        // IPv6: loopback, unspecified, unique-local fc00::/7, link-local fe80::/10,
        // and IPv4-mapped forms which are re-checked as IPv4.
        $v6_blocked = [
            [ '::', 128 ],
            [ '::1', 128 ],
            [ 'fc00::', 7 ],
            [ 'fe80::', 10 ],
            [ 'ff00::', 8 ],
        ];
        foreach ( $v6_blocked as [ $net, $bits ] ) {
            if ( self::in_subnet( $packed, $net, $bits ) ) {
                return false;
            }
        }
        $mapped = self::mapped_ipv4( $packed );

        return $mapped === null ? true : self::is_public_ip( $mapped );
    }

    /**
     * @return list<string>
     */
    public static function addresses_for( string $host ): array {
        if ( self::$resolver !== null ) {
            $out = ( self::$resolver )( $host );

            return is_array( $out ) ? array_values( array_map( 'strval', $out ) ) : [];
        }

        if ( filter_var( $host, FILTER_VALIDATE_IP ) !== false ) {
            return [ $host ];
        }

        $addresses = [];
        if ( function_exists( 'dns_get_record' ) ) {
            $records = dns_get_record( $host, DNS_A | DNS_AAAA );
            if ( is_array( $records ) ) {
                foreach ( $records as $record ) {
                    if ( isset( $record['ip'] ) ) {
                        $addresses[] = (string) $record['ip'];
                    }
                    if ( isset( $record['ipv6'] ) ) {
                        $addresses[] = (string) $record['ipv6'];
                    }
                }
            }
        }
        if ( $addresses === [] && function_exists( 'gethostbynamel' ) ) {
            $v4 = gethostbynamel( $host );
            if ( is_array( $v4 ) ) {
                $addresses = $v4;
            }
        }

        return array_values( array_unique( array_filter( $addresses ) ) );
    }

    private static function in_subnet( string $packed, string $network, int $bits ): bool {
        $net = inet_pton( $network );
        if ( $net === false || strlen( $net ) !== strlen( $packed ) ) {
            return false;
        }

        $full_bytes = intdiv( $bits, 8 );
        $rest_bits  = $bits % 8;

        if ( $full_bytes > 0 && substr( $packed, 0, $full_bytes ) !== substr( $net, 0, $full_bytes ) ) {
            return false;
        }
        if ( $rest_bits === 0 ) {
            return true;
        }

        $mask = chr( 0xFF << ( 8 - $rest_bits ) & 0xFF );

        return ( $packed[ $full_bytes ] & $mask ) === ( $net[ $full_bytes ] & $mask );
    }

    private static function mapped_ipv4( string $packed ): ?string {
        if ( strlen( $packed ) !== 16 ) {
            return null;
        }
        if ( substr( $packed, 0, 12 ) !== str_repeat( "\0", 10 ) . "\xff\xff" ) {
            return null;
        }
        $v4 = inet_ntop( substr( $packed, 12 ) );

        return $v4 === false ? null : $v4;
    }
}
