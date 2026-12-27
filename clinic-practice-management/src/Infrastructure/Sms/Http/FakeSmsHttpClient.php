<?php

declare(strict_types=1);

namespace ClinicCore\Infrastructure\Sms\Http;

/**
 * A recording double for `SmsHttpClient`.
 *
 * It answers from a prepared queue and keeps a copy of each request it was
 * given, so a test can assert the URL, the headers and the body that a provider
 * built.
 *
 * This exists so the provider tests can run WITHOUT a real SMS account. A test
 * that uses this class proves the request shape only; it does NOT prove that
 * the provider accepts the request, and it does NOT prove delivery to a handset.
 * The box asks for that sentence to be said plainly, and it is said here and in
 * the mission report.
 */
final class FakeSmsHttpClient implements SmsHttpClient {

    /** @var list<array{method:string,url:string,headers:array<string,string>,body:string}> */
    public array $requests = [];

    /** @var list<array{status:int, body:string, headers:array<string,string>, error:string|null}> */
    private array $responses = [];

    /** @param array{status:int, body:string, headers?:array<string,string>, error?:string|null} $response */
    public function queue( array $response ): void {
        $headers = [];
        foreach ( (array) ( $response['headers'] ?? [] ) as $name => $value ) {
            $headers[ strtolower( (string) $name ) ] = (string) $value;
        }
        $this->responses[] = [
            'status'  => (int) $response['status'],
            'body'    => (string) $response['body'],
            'headers' => $headers,
            'error'   => $response['error'] ?? null,
        ];
    }

    public function post( string $url, array $headers, string $body, int $timeout_sec ): array {
        $this->requests[] = [ 'method' => 'POST', 'url' => $url, 'headers' => $headers, 'body' => $body ];

        return $this->next();
    }

    public function get( string $url, array $headers, int $timeout_sec ): array {
        $this->requests[] = [ 'method' => 'GET', 'url' => $url, 'headers' => $headers, 'body' => '' ];

        return $this->next();
    }

    /** @return array{method:string,url:string,headers:array<string,string>,body:string} */
    public function lastRequest(): array {
        return $this->requests === [] ? [ 'method' => '', 'url' => '', 'headers' => [], 'body' => '' ] : $this->requests[ count( $this->requests ) - 1 ];
    }

    public function reset(): void {
        $this->requests  = [];
        $this->responses = [];
    }

    /** @return array{status:int, body:string, headers:array<string,string>, error:string|null} */
    private function next(): array {
        if ( $this->responses !== [] ) {
            return array_shift( $this->responses );
        }

        return [ 'status' => 200, 'body' => '{}', 'headers' => [], 'error' => null ];
    }
}
