<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Config\StabilityRule;
use ErnestDefoe\Millwright\Host\Web;
use ErnestDefoe\Millwright\Work\PackagistEntries;
use ErnestDefoe\Millwright\Work\PrivateIndex;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * The rule: this produces a HINT, never a promise.
 *
 * "3.6.0 exists" and "you can have 3.6.0" are different questions, and only a
 * resolve answers the second. Conflating them makes update badges wrong, and a
 * badge people learn to distrust is
 * worse than no badge.
 */
class UpdateCheckTest extends TestCase
{
    private string $cache;

    protected function setUp(): void
    {
        $this->cache = sys_get_temp_dir().'/mw-upd-'.bin2hex(random_bytes(6)).'.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
    }

    private function check(): UpdateCheck
    {
        return new UpdateCheck($this->cache);
    }

    private function feed(array $map): callable
    {
        return fn (string $name) => $map[$name] ?? null;
    }

    public function test_it_finds_a_newer_stable_release(): void
    {
        $result = $this->check()->refresh(
            ['fof/pwa' => '2.0.0-beta.3'],
            $this->feed(['fof/pwa' => ['2.0.0-beta.3', '2.0.0-beta.4']])
        );

        $this->assertSame(['from' => '2.0.0-beta.3', 'to' => '2.0.0-beta.4'], $result['updates']['fof/pwa']);
    }

    public function test_an_up_to_date_package_is_not_reported(): void
    {
        $result = $this->check()->refresh(
            ['a/b' => '2.0.0'],
            $this->feed(['a/b' => ['1.0.0', '2.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_v_prefix_does_not_invent_an_update(): void
    {
        // "v2.0.0" and "2.0.0" are the same release. Reporting one as newer than
        // the other is the classic way a badge becomes permanent noise.
        $result = $this->check()->refresh(
            ['a/b' => '2.0.0'],
            $this->feed(['a/b' => ['v2.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_site_on_a_dev_branch_is_not_offered_a_tagged_release(): void
    {
        /*
         * And vice versa. Mixing them produces "update available: dev-main"
         * on a forum deliberately pinned to a stable tag, which trains people to
         * ignore the badge entirely.
         */
        $result = $this->check()->refresh(
            ['a/b' => 'dev-main'],
            $this->feed(['a/b' => ['dev-main', '1.0.0', '2.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_site_on_a_stable_tag_is_not_offered_a_dev_branch(): void
    {
        $result = $this->check()->refresh(
            ['a/b' => '1.0.0'],
            $this->feed(['a/b' => ['dev-main', '1.0.0']])
        );

        $this->assertSame([], $result['updates']);
    }

    public function test_a_package_it_cannot_check_is_named_rather_than_assumed_current(): void
    {
        // Leaving a private package out would imply it is up to date, which is
        // a guess presented as a fact.
        $result = $this->check()->refresh(
            ['public/one' => '1.0.0', 'private/two' => '1.0.0'],
            $this->feed(['public/one' => ['1.0.0']])
        );

        $this->assertSame(['private/two'], $result['uncheckable']);
    }

    public function test_the_answer_is_cached_and_ages(): void
    {
        $check = new UpdateCheck($this->cache, freshFor: 3600);

        $this->assertTrue($check->isStale(), 'never checked is stale');

        $check->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['2.0.0']]));

        $this->assertFalse($check->isStale());
        $this->assertSame(['from' => '1.0.0', 'to' => '2.0.0'], $check->cached()['updates']['a/b']);
    }

    public function test_only_extensions_and_flarum_itself_are_worth_checking(): void
    {
        /*
         * Run against a real forum this returned 59 "updates", nearly all
         * transitive — illuminate/collections 13.30.0 → 13.30.1, guzzle 7 → 8.
         * Nobody updates those individually; they arrive with the extension that
         * needs them, and several are pinned by flarum/core so the newer version
         * cannot be installed at all. A badge showing 59 when 4 things matter is
         * a badge people stop reading.
         */
        $interesting = $this->check()->interesting([
            ['name' => 'ernestdefoe/page-builder', 'version' => '3.5.0', 'type' => 'flarum-extension'],
            ['name' => 'flarum/core', 'version' => '2.0.0-rc.8', 'type' => 'library'],
            ['name' => 'illuminate/collections', 'version' => '13.30.0', 'type' => 'library'],
            ['name' => 'guzzlehttp/guzzle', 'version' => '7.15.5', 'type' => 'library'],
        ]);

        $this->assertSame(
            ['ernestdefoe/page-builder', 'flarum/core'],
            array_keys($interesting)
        );
    }

    public function test_a_library_the_forum_requires_itself_is_checked_and_its_dependencies_are_not(): void
    {
        /*
         * fof/redis is a Composer library, not an extension, so it went
         * unreported and its stable release unseen (Ernest, 2026-10-10). The
         * forum requires it in its own composer.json; predis/predis arrives
         * with it, and nobody chose that.
         */
        $interesting = $this->check()->interesting([
            ['name' => 'fof/redis', 'version' => 'v2.0.0-rc.3', 'type' => 'library'],
            ['name' => 'predis/predis', 'version' => 'v2.4.0', 'type' => 'library'],
            ['name' => 'ernestdefoe/page-builder', 'version' => '3.5.0', 'type' => 'flarum-extension'],
        ], ['fof/redis', 'ernestdefoe/page-builder']);

        $this->assertSame(['fof/redis', 'ernestdefoe/page-builder'], array_keys($interesting));
    }

    public function test_direct_requires_are_packages_not_platform_requirements(): void
    {
        $dir = sys_get_temp_dir().'/mw-req-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir.'/composer.json', json_encode(['require' => [
            'php' => '^8.3', 'ext-json' => '*', 'lib-pcre' => '*', 'flarum/core' => '^2.0', 'fof/redis' => '^2.0',
        ]]));

        try {
            $this->assertSame(['flarum/core', 'fof/redis'], UpdateCheck::directRequires($dir.'/composer.json'));
            $this->assertSame([], UpdateCheck::directRequires($dir.'/missing.json'));
        } finally {
            unlink($dir.'/composer.json');
            rmdir($dir);
        }
    }

    public function test_a_never_checked_cache_reads_as_empty_rather_than_erroring(): void
    {
        $cached = $this->check()->cached();

        $this->assertNull($cached['checkedAt']);
        $this->assertSame([], $cached['updates']);
    }

    /**
     * A branch install is not a failed check.
     *
     * `dev-main` has no version to be newer than, and whether the branch has
     * moved is something only a resolve can answer. Counting these as
     * "could not be checked" told an admin that four extensions were a problem
     * when they were reachable and fine — two wrong things in one sentence.
     */
    public function test_a_branch_install_is_reported_as_tracking_not_as_uncheckable(): void
    {
        $check = new UpdateCheck($this->cache);

        $result = $check->refresh(
            ['vendor/branchy' => 'dev-main', 'vendor/tagged' => '1.0.0'],
            fn (string $name) => $name === 'vendor/tagged' ? ['1.0.0', '1.1.0'] : null
        );

        $this->assertSame(['vendor/branchy'], $result['tracking']);
        $this->assertSame([], $result['uncheckable']);
        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0'], $result['updates']['vendor/tagged']);
    }

    /** And it costs no request, which is what keeps a nightly check cheap. */
    public function test_a_branch_install_is_never_fetched(): void
    {
        $check = new UpdateCheck($this->cache);
        $asked = [];

        $check->refresh(
            ['vendor/branchy' => 'dev-main', 'vendor/other' => '1.x-dev'],
            function (string $name) use (&$asked) {
                $asked[] = $name;

                return null;
            }
        );

        $this->assertSame([], $asked, 'Nothing to ask: neither has a version to compare.');
    }

    /** Something genuinely unreachable is still named, not quietly dropped. */
    public function test_an_unreachable_package_is_still_reported(): void
    {
        $check = new UpdateCheck($this->cache);

        $result = $check->refresh(['vendor/private' => '1.0.0'], fn () => null);

        $this->assertSame(['vendor/private'], $result['uncheckable']);
        $this->assertSame([], $result['tracking']);
    }

    /**
     * A fresh install has no storage/millwright yet — nothing makes it until
     * the first run. The check used to write into the missing directory, the @
     * hid it, and the screen said "Not checked yet" forever.
     */
    public function test_the_result_is_kept_when_its_directory_does_not_exist_yet(): void
    {
        $dir = sys_get_temp_dir().'/mw-fresh-'.bin2hex(random_bytes(6));
        $check = new UpdateCheck($dir.'/millwright/updates.json');

        $check->refresh(['a/b' => '1.0.0'], fn () => ['1.0.0', '1.1.0']);

        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0'], $check->cached()['updates']['a/b'] ?? null);
        $this->assertFalse($check->isStale());

        @unlink($dir.'/millwright/updates.json');
        @rmdir($dir.'/millwright');
        @rmdir($dir);
    }

    /**
     * ClaudiusH, 2026-10-07: straight after updating Mobile Tab to 2.0.1 its
     * card still offered "2.0.0 → 2.0.1", from the check saved before it.
     */
    public function test_an_update_already_installed_is_no_longer_offered(): void
    {
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => [
            'acpl/mobile-tab' => ['from' => '2.0.0', 'to' => '2.0.1'],
            'ernestdefoe/millwright' => ['from' => 'v1.13.0', 'to' => 'v1.14.0'],
            'fof/upload' => ['from' => '2.0.0-beta.7', 'to' => '2.0.2'],
            'acme/gone' => ['from' => '1.0.0', 'to' => '1.1.0'],
        ]]));
        $lock = $this->cache.'.lock';
        file_put_contents($lock, json_encode(['packages' => [
            ['name' => 'acpl/mobile-tab', 'type' => 'flarum-extension', 'version' => '2.0.1'],
            ['name' => 'ernestdefoe/millwright', 'type' => 'flarum-extension', 'version' => 'v1.14.0'],
            ['name' => 'fof/upload', 'type' => 'flarum-extension', 'version' => '2.0.0'],
        ]]));

        $updates = $this->check()->current($lock)['updates'];
        @unlink($lock);

        $this->assertSame(['fof/upload', 'acme/gone'], array_keys($updates));
        // Part of the way there: still offered, from where it really is now.
        $this->assertSame(['from' => '2.0.0', 'to' => '2.0.2'], $updates['fof/upload']);
    }

    public function test_p2_is_expanded_so_every_version_gets_its_release_link(): void
    {
        // As Packagist sends it: source on the first entry only, inherited after.
        [$versions, $notes] = PackagistEntries::read([
            ['version' => 'v1.2.0', 'source' => ['url' => 'https://github.com/acme/widget.git', 'type' => 'git']],
            ['version' => 'v1.1.0'],
            ['version' => 'dev-main'],
        ]);

        $this->assertSame(['v1.2.0', 'v1.1.0', 'dev-main'], $versions);
        $this->assertSame([
            'v1.2.0' => 'https://github.com/acme/widget/releases/tag/v1.2.0',
            'v1.1.0' => 'https://github.com/acme/widget/releases/tag/v1.1.0',
        ], $notes);
    }

    public function test_an_unset_source_stops_being_inherited(): void
    {
        [, $notes] = PackagistEntries::read([
            ['version' => '2.0.0', 'source' => ['url' => 'https://github.com/acme/widget.git']],
            ['version' => '1.0.0', 'source' => '__unset'],
        ]);

        $this->assertSame(['2.0.0'], array_keys($notes));
    }

    public function test_only_github_tags_get_a_release_link(): void
    {
        $this->assertSame('https://github.com/a/b/releases/tag/1.0.0', PackagistEntries::releaseUrl('git@github.com:a/b.git', '1.0.0'));
        $this->assertSame('https://github.com/a/b.c/releases/tag/1.0.0', PackagistEntries::releaseUrl('https://github.com/a/b.c', '1.0.0'));
        $this->assertNull(PackagistEntries::releaseUrl('https://gitlab.com/a/b.git', '1.0.0'));
        $this->assertNull(PackagistEntries::releaseUrl('https://github.com/a/b.git', 'dev-main'));
        $this->assertNull(PackagistEntries::releaseUrl('https://github.com.evil.example/a/b.git', '1.0.0'));
    }

    public function test_an_update_carries_its_release_link_and_keeps_it_after_a_partial_update(): void
    {
        $check = $this->check();
        $notes = new \ReflectionProperty(UpdateCheck::class, 'releaseNotes');
        $notes->setValue($check, ['a/b' => ['3.0.0' => 'https://github.com/a/b/releases/tag/3.0.0']]);

        $result = $check->refresh(['a/b' => '1.0.0'], $this->feed(['a/b' => ['1.0.0', '2.0.0', '3.0.0']]));

        $this->assertSame('https://github.com/a/b/releases/tag/3.0.0', $result['updates']['a/b']['notes']);

        $lock = $this->cache.'.lock';
        file_put_contents($lock, json_encode(['packages' => [['name' => 'a/b', 'version' => '2.0.0', 'type' => 'flarum-extension']]]));
        $current = $check->current($lock);
        @unlink($lock);

        $this->assertSame(['from' => '2.0.0', 'to' => '3.0.0', 'notes' => 'https://github.com/a/b/releases/tag/3.0.0'], $current['updates']['a/b']);
    }

    public function test_a_private_package_gets_its_release_link_from_the_second_source(): void
    {
        $result = $this->check()->refresh(
            ['acme/paid' => '1.0.0'],
            $this->feed(['acme/paid' => ['1.0.0', '1.1.0']]),
            fn (string $name) => $name === 'acme/paid' ? ['1.1.0' => 'https://github.com/acme/paid/releases/tag/1.1.0'] : [],
        );

        $this->assertSame('https://github.com/acme/paid/releases/tag/1.1.0', $result['updates']['acme/paid']['notes']);
    }

    /**
     * Claudius, 2026-11-23: a 2.0.2 forum on stable installed the 2.0 version
     * of an extension whose newest release needs flarum/core ^2.1, and the
     * check then offered that release anyway.
     *
     * @return list<array<string,mixed>> Packagist p2 entries, minified
     */
    private function entries(): array
    {
        return [
            ['name' => 'acme/ext', 'version' => '1.2.0-beta.1', 'require' => ['flarum/core' => '^2.1.0-beta.1']],
            ['version' => '1.1.0', 'require' => ['flarum/core' => '^2.1']],
            ['version' => '1.0.1', 'require' => ['flarum/core' => '^2.0']],
            ['version' => '1.0.0'],
        ];
    }

    private function siteCheck(array $root, string $installed = '1.0.0', string $core = '2.0.2'): array
    {
        $path = $this->cache.'.composer.json';
        file_put_contents($path, json_encode($root));
        $check = $this->check()->forRoot(StabilityRule::fromComposerJson($path));
        unlink($path);

        return $check->refresh(
            ['flarum/core' => $core, 'acme/ext' => $installed],
            fn (string $name) => $name === 'acme/ext' ? $check->remember($name, $this->entries()) : null
        )['updates'];
    }

    public function test_a_version_whose_core_requirement_the_forum_cannot_meet_is_not_offered(): void
    {
        $this->assertSame(['from' => '1.0.0', 'to' => '1.0.1', 'core' => '^2.0'], $this->siteCheck(['minimum-stability' => 'stable'])['acme/ext']);
        $this->assertArrayNotHasKey('acme/ext', $this->siteCheck(['minimum-stability' => 'stable'], '1.0.1'));
    }

    public function test_the_same_version_is_offered_once_core_meets_it(): void
    {
        $this->assertSame('1.1.0', $this->siteCheck(['minimum-stability' => 'stable'], '1.0.1', '2.1.0')['acme/ext']['to']);
    }

    public function test_a_beta_is_offered_only_where_the_forum_allows_betas(): void
    {
        $this->assertSame('1.1.0', $this->siteCheck(['minimum-stability' => 'stable'], '1.0.1', '2.1.0-beta.1')['acme/ext']['to']);
        $this->assertSame('1.2.0-beta.1', $this->siteCheck(['minimum-stability' => 'beta'], '1.0.1', '2.1.0-beta.1')['acme/ext']['to']);
        $this->assertSame('1.2.0-beta.1', $this->siteCheck(['require' => ['acme/ext' => '^1.0@beta']], '1.0.1', '2.1.0-beta.1')['acme/ext']['to']);
    }

    public function test_under_prefer_stable_a_newer_beta_waits_for_its_stable_release(): void
    {
        $this->assertSame('1.1.0', $this->siteCheck(['minimum-stability' => 'beta', 'prefer-stable' => true], '1.0.1', '2.1.0-beta.1')['acme/ext']['to']);
    }

    public function test_without_the_forum_s_composer_json_nothing_is_filtered(): void
    {
        $check = $this->check();
        $result = $check->refresh(['flarum/core' => '2.0.2', 'acme/ext' => '1.0.0'], fn (string $name) => $name === 'acme/ext' ? $check->remember($name, $this->entries()) : null);

        $this->assertSame('1.2.0-beta.1', $result['updates']['acme/ext']['to']);
    }

    public function test_a_requirement_removed_with_unset_no_longer_holds_a_version_back(): void
    {
        $check = $this->check();
        $versions = $check->remember('acme/ext', [
            ['name' => 'acme/ext', 'version' => '1.2.0', 'require' => ['flarum/core' => '^2.1']],
            ['version' => '1.1.0', 'require' => '__unset'],
            ['version' => '1.0.0', 'require' => ['flarum/core' => '^2.0']],
        ]);
        $check->forRoot(new StabilityRule());

        $result = $check->refresh(['flarum/core' => '2.0.2', 'acme/ext' => '1.0.0'], fn (string $name) => $name === 'acme/ext' ? $versions : null);

        $this->assertSame('1.1.0', $result['updates']['acme/ext']['to']);
    }

    public function test_a_numbered_core_branch_is_compared_and_a_named_one_is_not(): void
    {
        $this->assertTrue(UpdateCheck::coreRuns('2.x-dev', '^2.1'));
        $this->assertFalse(UpdateCheck::coreRuns('2.x-dev', '^3.0'));
        $this->assertTrue(UpdateCheck::coreRuns('dev-main', '^3.0'));
        $this->assertFalse(UpdateCheck::coreRuns('v2.0.2', '^2.1'));
        $this->assertTrue(UpdateCheck::coreRuns('v2.0.2', null));
    }

    public function test_a_constraint_composer_cannot_read_is_a_no(): void
    {
        $this->assertFalse(UpdateCheck::coreRuns('2.0.2', 'not a constraint'));
    }

    public function test_self_version_means_the_version_itself(): void
    {
        [, , $core] = PackagistEntries::read([['name' => 'flarum/tags', 'version' => 'v2.1.0', 'require' => ['flarum/core' => 'self.version']]]);

        $this->assertSame(['v2.1.0' => 'v2.1.0'], $core);
        $this->assertFalse(UpdateCheck::coreRuns('2.0.2', $core['v2.1.0']));
    }

    public function test_a_protected_release_the_core_cannot_run_is_not_offered(): void
    {
        $protected = new class extends PrivateIndex {
            public function __construct()
            {
            }

            public function versionsFor(string $package): ?array
            {
                return $package === 'acme/paid' ? ['1.0.0', '1.1.0', '1.2.0'] : null;
            }

            public function coreRequirementsFor(string $package): array
            {
                return ['1.2.0' => '^2.1', '1.1.0' => '^2.0'];
            }

            public function releaseNotesFor(string $package): array
            {
                return [];
            }
        };

        // Packagist does not know it, so the protected repository answers.
        $web = new Web(new Client(['handler' => HandlerStack::create(new MockHandler([new Response(404), new Response(404)]))]));

        $result = $this->check()->forRoot(new StabilityRule())->refreshWith(['flarum/core' => '2.0.2', 'acme/paid' => '1.0.0'], $protected, $web, 5.0);

        $this->assertSame(['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.0'], $result['updates']['acme/paid']);
    }

    /** The dashboard, the Installed tab and release notes read the saved check, not a fresh one. */
    public function test_a_saved_update_the_forum_cannot_install_is_dropped_when_read(): void
    {
        $dir = dirname($this->cache).'/mw-site-'.bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir.'/composer.json', json_encode(['require' => ['acme/a' => '^1.0', 'acme/b' => '^1.0', 'acme/c' => '^1.0']]));
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'rules' => UpdateCheck::RULES, 'updates' => [
            'acme/a' => ['from' => '1.0.0', 'to' => '1.1.0', 'core' => '^2.1'],
            'acme/b' => ['from' => '1.0.0', 'to' => '1.1.0-beta.1'],
            'acme/c' => ['from' => '1.0.0', 'to' => '1.0.1', 'core' => '^2.0'],
        ]]));

        $lock = fn (string $core) => file_put_contents($dir.'/composer.lock', json_encode(['packages' => [
            ['name' => 'flarum/core', 'version' => $core, 'type' => 'library'],
            ['name' => 'acme/a', 'version' => '1.0.0', 'type' => 'flarum-extension'],
            ['name' => 'acme/b', 'version' => '1.0.0', 'type' => 'flarum-extension'],
            ['name' => 'acme/c', 'version' => '1.0.0', 'type' => 'flarum-extension'],
        ]]));

        $lock('v2.0.2');
        $this->assertSame(['acme/c'], array_keys($this->check()->current($dir.'/composer.lock')['updates']));

        $lock('v2.1.0');
        $this->assertSame(['acme/a', 'acme/c'], array_keys($this->check()->current($dir.'/composer.lock')['updates']));

        array_map('unlink', glob($dir.'/*') ?: []);
        rmdir($dir);
    }

    public function test_a_check_saved_before_these_rules_is_stale(): void
    {
        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'updates' => []]));
        $this->assertTrue($this->check()->isStale());

        file_put_contents($this->cache, json_encode(['checkedAt' => time(), 'rules' => UpdateCheck::RULES, 'updates' => []]));
        $this->assertFalse($this->check()->isStale());
    }
}
