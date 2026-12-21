<?php

namespace App\Services\Helpers;

use App\Helpers\OutboundUrlGuard;
use Exception;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

/**
 * Fetches links that users or administrators enter, so the Panel cannot be used
 * to reach its own network. OutboundUrlGuard checks that every address of a
 * link's host is public, the connection is made to the addresses that were
 * checked, and each redirect is checked the same way.
 */
class ExternalUrlFetcher
{
    public function __construct(private readonly OutboundUrlGuard $urlGuard) {}

    /**
     * Whether a link only points at public addresses, so the Panel and its nodes
     * may fetch it.
     */
    public function isPublicUrl(string $url): bool
    {
        return $this->resolve($url) !== null;
    }

    /**
     * Reads up to $maxBytes of a link over cURL, the only Guzzle handler that can
     * connect to the address that was checked. Redirects are followed by hand, so
     * each address they lead to is checked and connected to the same way; download
     * links on GitHub and many CDNs redirect to the file.
     *
     * Returns null when the link is not public or gave nothing usable. A download
     * longer than $maxBytes is cut off at that length.
     *
     * @param  array<string, string>  $headers
     */
    public function fetch(string $url, int $maxBytes, int $maxRedirects = 0, array $headers = [], float $deadline = 15): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $deadline = microtime(true) + $deadline;
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $remaining = $deadline - microtime(true);
            $resolve = $this->resolve($url);
            if ($resolve === null || $remaining <= 0) {
                return null;
            }

            $result = $this->fetchOnce($url, $resolve, $remaining, $maxBytes, $headers);
            if (!is_array($result)) {
                return $result;
            }

            try {
                $url = (string) UriResolver::resolve(new Uri($url), new Uri($result['location']));
            } catch (InvalidArgumentException) {
                // A redirect to a location that is not a link gives nothing to read.
                return null;
            }
        }

        return null;
    }

    /**
     * Reads one link at the checked address. The download is stopped once
     * $maxBytes have arrived. Returns the bytes read, null when the link gave
     * nothing usable, or the location of a redirect.
     *
     * @param  string[]  $resolve
     * @param  array<string, string>  $headers
     * @return string|array{location: string}|null
     */
    private function fetchOnce(string $url, array $resolve, float $timeout, int $maxBytes, array $headers): string|array|null
    {
        $sink = fopen('php://temp', 'w+b');
        if ($sink === false) {
            return null;
        }

        $successful = false;
        $response = null;

        try {
            $response = Http::setHandler(new CurlHandler())
                ->timeout((int) ceil($timeout))
                ->connectTimeout((int) ceil(min(5, $timeout)))
                ->withHeaders($headers)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => $resolve],
                    'sink' => $sink,
                    'on_headers' => function (ResponseInterface $response) use (&$successful) {
                        $status = $response->getStatusCode();
                        $successful = $status >= 200 && $status < 300;
                        if (!$successful && ($status < 300 || $status >= 400)) {
                            throw new Exception('The link could not be downloaded.');
                        }
                    },
                    'progress' => function ($total, int $downloaded) use ($maxBytes) {
                        if ($downloaded >= $maxBytes) {
                            throw new Exception('Enough of the link was downloaded.');
                        }
                    },
                ])
                ->get($url);
        } catch (Exception) {
            // Stopping the download, or the deadline, ends the request with an error.
            // What arrived before that is still in the sink.
        }

        if ($response?->redirect() && $response->header('Location') !== '') {
            fclose($sink);

            return ['location' => $response->header('Location')];
        }

        if ($response !== null) {
            // The response body is the sink.
            $body = $response->successful() ? substr($response->body(), 0, $maxBytes) : false;
        } else {
            rewind($sink);
            $body = $successful ? stream_get_contents($sink, $maxBytes) : false;
        }
        fclose($sink);

        return is_string($body) && $body !== '' ? $body : null;
    }

    /**
     * The CURLOPT_RESOLVE entries for a link whose host only has public addresses,
     * see OutboundUrlGuard, or null when it may not be requested.
     *
     * @return string[]|null
     */
    private function resolve(string $url): ?array
    {
        // Credentials in a link would be sent to the host, keep them out.
        if (parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) {
            return null;
        }

        return $this->urlGuard->resolve($url);
    }
}
