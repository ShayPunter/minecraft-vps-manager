<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What CI runs is pinned, and new package versions wait a week (#7183).
 */
class WorkflowsTest extends TestCase
{
    private const ROOT = __DIR__.'/../../';

    /**
     * @return array<string, array{string}>
     */
    public static function workflows(): array
    {
        $files = glob(self::ROOT.'.github/workflows/*.y*ml') ?: [];

        return array_combine(array_map(basename(...), $files), array_map(fn (string $file) => [$file], $files));
    }

    #[DataProvider('workflows')]
    public function test_every_action_is_pinned_to_a_commit_with_its_version(string $file): void
    {
        preg_match_all('/^\s*(?:- )?uses:\s*(.+?)\r?$/m', (string) file_get_contents($file), $uses);

        $this->assertNotEmpty($uses[1]);
        foreach ($uses[1] as $action) {
            $this->assertMatchesRegularExpression('/^[\w.\/-]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/', $action);
        }
    }

    #[DataProvider('workflows')]
    public function test_every_image_is_pinned_to_a_digest(string $file): void
    {
        preg_match_all('/^\s*(?:image|container):\s*(.+?)\r?$/m', (string) file_get_contents($file), $images);

        $this->assertNotEmpty($images[1]);
        foreach ($images[1] as $image) {
            $this->assertMatchesRegularExpression('/^[\w.\/-]+@sha256:[0-9a-f]{64} # \S+$/', $image);
        }

        $this->assertMatchesRegularExpression('/alpine@sha256:[0-9a-f]{64} sleep/', (string) file_get_contents(self::ROOT.'tests/ftps/server.sh'));
    }

    public function test_new_package_versions_wait_a_week(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'composer.json'), true);

        $this->assertSame('7 days', $composer['config']['policy']['cooldown']['period'] ?? null);
        $this->assertMatchesRegularExpression('/^min-release-age=7\r?$/m', (string) file_get_contents(self::ROOT.'.npmrc'));

        $dependabot = (string) file_get_contents(self::ROOT.'.github/dependabot.yml');
        $this->assertSame(
            substr_count($dependabot, '- package-ecosystem:'),
            preg_match_all('/^      default-days: 7\r?$/m', $dependabot),
        );
    }

    /** Dependabot doesn't move these, so nothing else would notice that they drifted apart. */
    public function test_vite_plus_and_its_core_move_together(): void
    {
        $package = json_decode((string) file_get_contents(self::ROOT.'package.json'), true);
        $lock = json_decode((string) file_get_contents(self::ROOT.'package-lock.json'), true);

        $core = $lock['packages']['node_modules/vite-plus']['dependencies']['vite'];
        $this->assertSame($core, $package['devDependencies']['vite']);
        $this->assertSame($core, $package['overrides']['vite']);
    }
}
