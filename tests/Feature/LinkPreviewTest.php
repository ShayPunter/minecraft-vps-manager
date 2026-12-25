<?php

namespace Tests\Feature;

use App\Models\Server;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\UsesFakeWorldStorage;
use Tests\TestCase;

/** What a chat shows for a pasted link (#6747): the server's HTML, no browser involved. */
class LinkPreviewTest extends TestCase
{
    use RefreshDatabase;
    use UsesFakeWorldStorage;

    /** @return array<string, string> the page's description, og: and twitter: tags */
    private function tags(string $path): array
    {
        $html = (string) $this->get($path)->assertOk()->getContent();
        preg_match_all('/<meta (?:name|property)="((?:og:|twitter:)[^"]+|description)" content="([^"]*)">/', $html, $found);
        $this->assertSame(array_unique($found[1]), $found[1], 'each tag once');

        return array_combine($found[1], $found[2]);
    }

    public function test_the_home_page_has_a_preview(): void
    {
        $tags = $this->tags('/');

        $this->assertSame('Play Minecraft with us', $tags['og:title']);
        $this->assertSame('Start the server, copy the address and join.', $tags['og:description']);
        $this->assertSame($tags['og:description'], $tags['description']);
        $this->assertSame('website', $tags['og:type']);
        $this->assertSame(url('/'), $tags['og:url']);
        $this->assertSame(url('/link-preview.png'), $tags['og:image']);
        $this->assertStringStartsWith('http', $tags['og:image']);
        $this->assertSame([1200, 630], array_slice((array) getimagesize(public_path('link-preview.png')), 0, 2));
    }

    public function test_a_share_link_gets_the_same_preview_and_never_names_the_server(): void
    {
        $this->useFakeWorldStorage();
        $server = Server::factory()->linkOnly()->create(['name' => 'Community SMP', 'description' => 'Our secret world']);
        $path = '/s/'.$server->share_token;

        $tags = $this->tags($path);
        $this->assertSame(url($path), $tags['og:url']);
        $this->assertStringNotContainsString('Community', implode(' ', $tags));
        $this->assertStringNotContainsString('secret', implode(' ', $tags));

        $home = $this->tags('/');
        unset($tags['og:url'], $home['og:url']);
        $this->assertSame($home, $tags);

        $this->get($path)
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');
    }
}
