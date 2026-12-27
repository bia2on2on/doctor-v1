<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Http;

/**
 * The single seam between a provider adapter and the network.
 *
 * Each provider builds a request and hands it to this interface; it does not
 * call curl, wp_remote_post or fsockopen itself. That is what lets the tests
 * in tests/Unit/Sms build and inspect the exact request each provider would
 * send WITHOUT contacting a real SMS account (box CHECKS: "each provider's
 * request with a faked HTTP layer (say that this is not real delivery)").
 */
interface SmsHttpClient {

    /**
     * The response shape carries the RESPONSE HEADERS as well as the body, so a
     * caller can read `Location` on a redirect. Header names are lower-cased.
     *
     * @param array<string, string> $headers
     * @return array{status:int, body:string, headers:array<string,string>, error:string|null}
     */
    public function post( string $url, array $headers, string $body, int $timeout_sec ): array;

    /**
     * @param array<string, string> $headers
     * @return array{status:int, body:string, headers:array<string,string>, error:string|null}
     */
    public function get( string $url, array $headers, int $timeout_sec ): array;
}
