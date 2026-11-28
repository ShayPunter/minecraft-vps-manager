<?php

namespace Tests\Feature\WorldStorage;

use App\WorldStorage\Links\CountingFilter;
use App\WorldStorage\Links\LinkProgress;
use App\WorldStorage\Links\LinkRefused;
use App\WorldStorage\Links\PinnedHttpsFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The link import's fetcher (#6094) over real sockets: a `php -S` server on 127.0.0.1 stands
 * in for the download host (the test-only `allowPlainLoopback` lets http:// and 127.0.0.1
 * through), and the resolver maps `downloads.test` to it, so the tests see the request go to
 * the pinned address with the host name in the Host header.
 */
class PinnedHttpsFetcherTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $docroot = '';

    public static function setUpBeforeClass(): void
    {
        self::$docroot = sys_get_temp_dir().'/mvm-link-server-'.bin2hex(random_bytes(4));
        mkdir(self::$docroot);
        file_put_contents(self::$docroot.'/router.php', <<<'PHP'
            <?php
            $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if ($path === '/world.zip') { header('Content-Length: 9'); echo "PK\x03\x04world"; return; }
            if ($path === '/host') { echo $_SERVER['HTTP_HOST'] ?? ''; return; }
            if ($path === '/relative/hop') { header('Location: ../world.zip', true, 302); return; }
            if ($path === '/redirect') { header('Location: /world.zip', true, 302); return; }
            if ($path === '/loop') { header('Location: /loop', true, 302); return; }
            if ($path === '/to-private') { header('Location: http://10.0.0.5/world.zip', true, 302); return; }
            if ($path === '/expired') { http_response_code(403); echo 'AccessDenied'; return; }
            http_response_code(404);
            PHP);

        for ($attempt = 0; $attempt < 5 && self::$server === null; $attempt++) {
            $port = random_int(20000, 40000);
            $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$docroot.'/router.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

            for ($i = 0; $i < 50 && is_resource($process); $i++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);

                if ($socket !== false) {
                    fclose($socket);
                    self::$server = $process;
                    self::$port = $port;
                    break;
                }

                usleep(100_000);
            }
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
        }

        @unlink(self::$docroot.'/router.php');
        @rmdir(self::$docroot);
    }

    private function fetcher(): PinnedHttpsFetcher
    {
        if (self::$server === null) {
            $this->markTestSkipped('php -S did not start.');
        }

        return new PinnedHttpsFetcher(fn (string $host): array => $host === 'downloads.test' ? ['127.0.0.1'] : [], 5, allowPlainLoopback: true);
    }

    private function url(string $path): string
    {
        return 'http://downloads.test:'.self::$port.$path;
    }

    public function test_it_downloads_from_the_pinned_address_with_the_host_name(): void
    {
        $download = $this->fetcher()->open($this->url('/world.zip'));
        $this->assertSame(9, $download->length);
        $this->assertSame("PK\x03\x04world", stream_get_contents($download->stream));

        $host = $this->fetcher()->open($this->url('/host'));
        $this->assertSame('downloads.test:'.self::$port, stream_get_contents($host->stream));
    }

    public function test_redirects_are_followed_and_checked(): void
    {
        $this->assertSame("PK\x03\x04world", stream_get_contents($this->fetcher()->open($this->url('/redirect'))->stream));
        $this->assertSame("PK\x03\x04world", stream_get_contents($this->fetcher()->open($this->url('/relative/hop'))->stream));

        foreach (['/loop' => 'The link redirected more than 5 times.', '/to-private' => '10.0.0.5 points at a private or local address, which isn\'t allowed.', '/expired' => 'The link answered HTTP 403 (it may have expired).', '/nothing' => 'The link answered HTTP 404.'] as $path => $message) {
            try {
                $this->fetcher()->open($this->url($path));
                $this->fail("{$path} should be refused.");
            } catch (LinkRefused $e) {
                $this->assertSame($message, $e->getMessage(), $path);
            }
        }
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function refusedLinks(): array
    {
        $private = 'downloads.example points at a private or local address, which isn\'t allowed.';

        return [
            'plain http' => ['http://downloads.example/w.zip', ['1.1.1.1'], 'Give a full https:// link.'],
            'no host' => ['https:///w.zip', [], 'Give a full https:// link.'],
            'user in the link' => ['https://user:pass@downloads.example/w.zip', ['1.1.1.1'], 'Links with a user name or password in them aren\'t allowed.'],
            'unknown host' => ['https://downloads.example/w.zip', [], "Couldn't find downloads.example."],
            'loopback' => ['https://downloads.example/w.zip', ['127.0.0.1'], $private],
            'private' => ['https://downloads.example/w.zip', ['10.1.2.3'], $private],
            'cloud metadata' => ['https://downloads.example/w.zip', ['169.254.169.254'], $private],
            'one bad address of two' => ['https://downloads.example/w.zip', ['1.1.1.1', '192.168.1.10'], $private],
            'ipv6 loopback' => ['https://downloads.example/w.zip', ['::1'], $private],
            'ipv6 unique local' => ['https://downloads.example/w.zip', ['fd00::1'], $private],
            'ip literal' => ['https://10.0.0.1/w.zip', [], '10.0.0.1 points at a private or local address, which isn\'t allowed.'],
        ];
    }

    /**
     * @param  list<string>  $addresses
     */
    #[DataProvider('refusedLinks')]
    public function test_links_that_could_reach_inside_are_refused(string $url, array $addresses, string $message): void
    {
        $fetcher = new PinnedHttpsFetcher(fn (string $host): array => $addresses, 5);

        $this->expectException(LinkRefused::class);
        $this->expectExceptionMessage($message);
        $fetcher->open($url);
    }

    public function test_public_addresses_pass(): void
    {
        $this->assertTrue(PinnedHttpsFetcher::isPublicAddress('1.1.1.1'));
        $this->assertTrue(PinnedHttpsFetcher::isPublicAddress('2606:4700:4700::1111'));
        $this->assertFalse(PinnedHttpsFetcher::isPublicAddress('100.64.0.1'), 'Carrier-grade NAT is not public.');
    }

    public function test_the_counting_filter_stops_past_the_cap_and_on_a_non_zip(): void
    {
        CountingFilter::register();
        $reported = [];

        $read = function (string $bytes, int $max) use (&$reported): LinkProgress {
            $stream = fopen('php://memory', 'w+b');
            $this->assertIsResource($stream);
            fwrite($stream, $bytes);
            rewind($stream);
            $progress = new LinkProgress($max, function (int $n) use (&$reported): void {
                $reported[] = $n;
            }, 0);
            stream_filter_append($stream, CountingFilter::NAME, STREAM_FILTER_READ, $progress);
            @stream_get_contents($stream);
            fclose($stream);

            return $progress;
        };

        $ok = $read("PK\x03\x04".str_repeat('x', 100), 1000);
        $this->assertNull($ok->error);
        $this->assertSame(104, $ok->bytes);
        $this->assertNotSame([], $reported);

        $big = $read("PK\x03\x04".str_repeat('x', 2000), 1000);
        $this->assertSame('The download is bigger than the 0 GB limit.', $big->error);

        $page = $read('<!doctype html>', 1000);
        $this->assertSame("That link didn't give a zip or tar.gz file (it may be a web page: use the direct download link).", $page->error);
    }
}
