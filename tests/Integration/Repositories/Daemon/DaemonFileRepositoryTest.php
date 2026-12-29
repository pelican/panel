<?php

namespace App\Tests\Integration\Repositories\Daemon;

use App\Exceptions\Http\Server\FileSizeTooLargeException;
use App\Exceptions\Repository\FileNotEditableException;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Tests\Integration\IntegrationTestCase;
use Closure;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Container\Container;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use Throwable;

class DaemonFileRepositoryTest extends IntegrationTestCase
{
    private const LIMIT = 64 * 1024;

    private const CHUNK = 8 * 1024;

    /** The number of body bytes the node has sent for the last request. */
    private int $sent = 0;

    /** What the node answers to the next request. */
    private Response $answer;

    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = $this->createServerModel();
        $this->fakeNode();
    }

    public function test_returns_the_contents_of_a_file_within_the_limit(): void
    {
        $contents = str_repeat('a', self::LIMIT);

        foreach ([true, false] as $announceLength) {
            $this->answerAsNode($contents, $announceLength);

            $this->assertSame($contents, $this->repository()->getContent('/server.properties', self::LIMIT));
        }
    }

    public function test_returns_the_contents_of_a_file_without_a_limit(): void
    {
        $contents = str_repeat('a', self::LIMIT * 2);

        $this->answerAsNode($contents, announceLength: false);

        $this->assertSame($contents, $this->repository()->getContent('/server.properties'));
    }

    public function test_does_not_download_a_file_whose_announced_size_is_over_the_limit(): void
    {
        $this->answerAsNode(str_repeat('a', self::LIMIT * 4), announceLength: true);

        try {
            $this->repository()->getContent('/world.dat', self::LIMIT);
            $this->fail('A file over the limit was returned.');
        } catch (FileSizeTooLargeException) {
        }

        $this->assertSame(0, $this->sent);
    }

    public function test_stops_downloading_a_file_without_announced_size_once_it_is_over_the_limit(): void
    {
        $this->answerAsNode(str_repeat('a', self::LIMIT * 4), announceLength: false);

        try {
            $this->repository()->getContent('/world.dat', self::LIMIT);
            $this->fail('A file over the limit was returned.');
        } catch (FileSizeTooLargeException) {
        }

        $this->assertLessThanOrEqual(self::LIMIT + self::CHUNK, $this->sent);
    }

    public function test_reports_files_the_node_refuses_or_cannot_find(): void
    {
        $this->answerAsNode('', announceLength: true, status: 400);
        $this->assertThrows(fn (): string => $this->repository()->getContent('/binary', self::LIMIT), FileNotEditableException::class);

        $this->answerAsNode('', announceLength: true, status: 404);
        $this->assertThrows(fn (): string => $this->repository()->getContent('/missing', self::LIMIT), FileNotFoundException::class);
    }

    private function repository(): DaemonFileRepository
    {
        return Container::getInstance()->make(DaemonFileRepository::class)->setServer($this->server);
    }

    private function answerAsNode(string $body, bool $announceLength, int $status = 200): void
    {
        $headers = ['User-Agent' => "Pelican Wings/v1.0.0 (id:{$this->server->node->daemon_token_id})"];
        if ($announceLength) {
            $headers['Content-Length'] = (string) strlen($body);
        }

        $this->answer = new Response($status, $headers, $body);
    }

    /**
     * Answers daemon requests the way curl delivers a node's response: the headers first,
     * then the body in chunks, running the request's on_headers, progress and on_stats callbacks.
     * An exception thrown by a callback stops the transfer, as it does in curl.
     */
    private function fakeNode(): void
    {
        Http::globalMiddleware(fn (): Closure => function (RequestInterface $request, array $options): PromiseInterface {
            $response = $this->answer;
            $body = (string) $response->getBody();
            $total = (int) $response->getHeaderLine('Content-Length');
            $this->sent = 0;

            try {
                if (isset($options['on_headers'])) {
                    $options['on_headers']($response);
                }

                foreach (str_split($body, self::CHUNK) as $chunk) {
                    $this->sent += strlen($chunk);

                    if (isset($options['progress'])) {
                        $options['progress']($total, $this->sent, 0, 0);
                    }
                }
            } catch (Throwable $exception) {
                return Create::rejectionFor(new ResponseException('An error was encountered during the transfer', $request, $response, $exception));
            } finally {
                if (isset($options['on_stats'])) {
                    $options['on_stats'](new TransferStats($request, $response));
                }
            }

            return Create::promiseFor($response);
        });
    }
}
