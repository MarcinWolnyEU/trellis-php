<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use RuntimeException;

/**
 * Plain-PHP HTTP GET for the dataset generators (no upstream peer): streams
 * only (`allow_url_fopen` + openssl), no curl/Guzzle, so the weekly job and a
 * local run need nothing beyond the PHP CLI. The generators take a
 * `callable(string, array<string, string>): array{body: string, headers: list<string>}`
 * so tests inject fixtures instead of touching the network.
 */
final class HttpFetch
{
    private const USER_AGENT = 'trellis-php-data-updater (+https://github.com/MarcinWolnyEU/trellis-php)';

    /** Headers that carry a credential: never sent across a redirect. */
    private const CREDENTIAL_HEADERS = ['authorization', 'apikey'];
    /** The only origin an `Authorization` header is sent to. */
    private const GITHUB_API = 'https://api.github.com/';

    /**
     * GET a URL with bounded retries. An `Authorization` header is sent only to
     * `https://api.github.com/…`, and a request carrying any credential header
     * follows no redirect (PHP's stream wrapper would resend the headers to
     * wherever the redirect points); a redirect then fails as a non-2xx answer.
     *
     * @param array<string, string> $headers
     * @return array{body: string, headers: list<string>}
     */
    public static function get(string $url, array $headers = [], int $attempts = 3): array
    {
        [$lines, $credentialed] = self::headerLines($url, $headers);
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $lines),
            'timeout' => 60,
            'ignore_errors' => true,
            'follow_location' => $credentialed ? 0 : 1,
        ]]);
        $failure = 'no response';
        for ($try = 1; $try <= $attempts; $try++) {
            $http_response_header = [];
            $body = @file_get_contents($url, false, $context);
            $responseHeaders = $http_response_header;
            $status = self::status($responseHeaders);
            if ($body !== false && $status >= 200 && $status < 300) {
                return ['body' => $body, 'headers' => $responseHeaders];
            }
            $failure = "HTTP {$status}";
            if ($status >= 400 && $status < 500 && $status !== 429) {
                break;
            }
            sleep($try * 2);
        }

        throw new RuntimeException("GET {$url} failed: {$failure}");
    }

    /**
     * The request header lines for `$url`, and whether one carries a credential.
     *
     * @param array<string, string> $headers
     * @return array{list<string>, bool}
     */
    public static function headerLines(string $url, array $headers): array
    {
        $lines = ['User-Agent: ' . self::USER_AGENT];
        $credentialed = false;
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if ($lower === 'authorization' && !str_starts_with($url, self::GITHUB_API)) {
                continue;
            }
            $credentialed = $credentialed || in_array($lower, self::CREDENTIAL_HEADERS, true);
            $lines[] = "{$name}: {$value}";
        }

        return [$lines, $credentialed];
    }

    /**
     * The URL of a `Link: <…>; rel="next"` header, or null on the last page.
     *
     * @param list<string> $headers
     */
    public static function nextLink(array $headers): ?string
    {
        foreach ($headers as $header) {
            if (stripos($header, 'link:') === 0 && preg_match('/<([^>]+)>\s*;\s*rel="next"/', $header, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }

    /** @param list<string> $headers */
    private static function status(array $headers): int
    {
        $status = 0;
        // Redirects append a status line per hop; the last one is the answer.
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return $status;
    }
}
