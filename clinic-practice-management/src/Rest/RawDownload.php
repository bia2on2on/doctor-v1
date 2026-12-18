<?php

declare(strict_types=1);

namespace ClinicCore\Rest;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Raw body delivery for the two protected file stream routes.
 *
 * Core sends the response headers first and then runs `rest_pre_serve_request`;
 * only when that filter leaves its first argument false does core encode the
 * response data as JSON and echo it. For a binary file body that encoding turns
 * the stored bytes into a quoted, escaped string, while the Content-Length
 * header that was already sent still describes the raw size.
 *
 * This helper joins `rest_pre_serve_request` once, for the exact response
 * object the stream callback just built. It echoes the raw bytes, reports the
 * request as served, and removes itself during that first run, so the filter is
 * not left behind for a later request in the same PHP process. Error responses
 * keep the normal REST path: the helper is armed only for a 2xx string body.
 */
final class RawDownload
{
    /**
     * @param WP_REST_Response $response The response object created for this download.
     * @param string           $bytes    The stored file bytes that the response carries.
     */
    public static function arm( WP_REST_Response $response, string $bytes ): void
    {
        $filter = static function ( $served, $result, $request ) use ( &$filter, $response, $bytes ): bool {
            remove_filter( 'rest_pre_serve_request', $filter );

            if ( true === $served ) {
                return true;
            }
            if ( $result !== $response || ! $request instanceof WP_REST_Request ) {
                return false;
            }
            if ( 'GET' !== $request->get_method() ) {
                return false;
            }
            $status = (int) $response->get_status();
            if ( $status < 200 || $status > 299 ) {
                return false;
            }

            echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw bytes of the authorized file download

            return true;
        };

        add_filter( 'rest_pre_serve_request', $filter, 10, 3 );
    }
}
