<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Api\Controller\StartController;
use ErnestDefoe\Millwright\Config\StabilityRule;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Plan\CorePrerelease;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\RunStore;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Tests\unit\Fakes;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use ErnestDefoe\Millwright\Work\Planner;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use Flarum\Foundation\Paths;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Ernest's test of 1.26.0 on dev (2026-12-06): a run that moved nothing said
 * it had finished updating, and a forum that prefers stable releases showed no
 * sign that Flarum 2.1.0-beta.3 was out. The nightly build gave way to the
 * newest beta or RC as its own choice beside the stable release.
 */
class DevFeedback1260Test extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-1260-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/r1', 0775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /** The panel reads "Nothing was updated" from this, not "Update finished". */
    public function test_a_finished_run_says_how_many_packages_it_changed(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->dir);
        $run = Run::start('r1', 1000)->finished(1001, 'Finished');

        StateFile::write($this->dir.'/r1/plan.json', ['changes' => [], 'sources' => []]);
        $this->assertSame(0, $store->present($run)['changed']);

        StateFile::write($this->dir.'/r1/plan.json', ['changes' => [['package' => 'a/b'], ['package' => 'c/d']], 'sources' => []]);
        $this->assertSame(2, $store->present($run)['changed']);

        // Still running: not known yet, and the plan is not read on every poll.
        $this->assertNull($store->present(Run::start('r1', 1000))['changed']);
    }

    /** A rolled-back run carries what its put-back found, so the page can say it plainly. */
    public function test_a_put_back_run_says_whether_the_forum_answered(): void
    {
        $store = new RunStore(EnglishTranslator::make(), $this->dir);
        StateFile::write($this->dir.'/r1/put-back.json', ['site' => 'answers']);

        $this->assertSame('answers', $store->present(Run::start('r1', 1000)->rolledBack(1001, 'undone'))['putBack']);
        $this->assertSame('', $store->present(Run::start('r1', 1000))['putBack'], 'Only a rolled-back run.');
    }

    /**
     * Flarum's main button offers the newest STABLE release, still held to the forum's rules (the 1.25.7 fix:
     * never a version the install would refuse). The newest beta or RC is kept apart as corePrerelease, for its
     * own button, whatever prefer-stable says.
     */
    public function test_flarum_offers_the_stable_release_and_the_prerelease_apart(): void
    {
        $versions = ['v2.0.1', 'v2.0.2', 'v2.0.3', 'v2.1.0-alpha.1', 'v2.1.0-beta.2', 'v2.1.0-beta.3', '2.x-dev'];

        foreach ([true, false] as $preferStable) {
            $rule = StabilityRule::fromArray(['minimum-stability' => 'beta', 'prefer-stable' => $preferStable]);
            $result = (new UpdateCheck($this->dir.'/updates.json'))->forRoot($rule)->refresh(['flarum/core' => 'v2.0.2'], fn () => $versions);

            $this->assertSame('v2.0.3', $result['updates']['flarum/core']['to'], 'prefer-stable '.var_export($preferStable, true));
            $this->assertSame(['from' => 'v2.0.2', 'to' => 'v2.1.0-beta.3', 'releasedWith' => []], $result['corePrerelease']);
        }
    }

    /** Even on a stable-only forum the pre-release is offered: its own requirements allow it (CorePrerelease). */
    public function test_a_stable_only_forum_is_still_offered_the_prerelease_but_never_on_the_main_button(): void
    {
        $rule = StabilityRule::fromArray(['minimum-stability' => 'stable', 'prefer-stable' => true]);
        $result = (new UpdateCheck($this->dir.'/updates.json'))->forRoot($rule)->refresh(['flarum/core' => 'v2.0.2'], fn () => ['v2.0.2', 'v2.1.0-rc.1']);

        $this->assertArrayNotHasKey('flarum/core', $result['updates']);
        $this->assertSame('v2.1.0-rc.1', $result['corePrerelease']['to']);
    }

    public function test_the_newest_prerelease_is_a_beta_or_rc_above_what_is_offered(): void
    {
        $this->assertSame('v2.1.0-rc.1', CorePrerelease::newest(['v2.1.0-beta.3', 'v2.1.0-rc.1', 'v2.2.0-alpha.1', '2.x-dev'], 'v2.0.2'));
        // Not one older than the stable release already on offer.
        $this->assertNull(CorePrerelease::newest(['v2.1.0-beta.3'], 'v2.1.0'));
        // Not from a forum tracking a branch.
        $this->assertNull(CorePrerelease::newest(['v2.1.0-beta.3'], 'dev-main'));
    }

    /**
     * prefer-stable keeps a forum on 2.0.2 when asked for ^2.0, and stable minimum-stability refuses a beta: the
     * button moved nothing on such a forum. The requirements say it instead, package by package.
     */
    public function test_a_prerelease_is_reached_through_the_requirements_not_the_stability_settings(): void
    {
        $json = ['require' => [
            'flarum/core' => '^2.0', 'fof/pwa' => '^2.0', 'acme/flagged' => '^1.0@beta', 'acme/branch' => 'dev-main',
            HandOver::MILLWRIGHT => '^1.25', HandOver::EXTENSION_MANAGER => '^2.1',
        ], 'minimum-stability' => 'stable', 'prefer-stable' => true];
        $packages = ['flarum/core', 'fof/pwa', 'acme/flagged', 'acme/branch', HandOver::MILLWRIGHT, HandOver::EXTENSION_MANAGER];

        $this->assertSame(['flarum/core' => '^2.1.0-beta.3', 'fof/pwa' => '^2.0@beta'], CorePrerelease::requirements($json, 'v2.1.0-beta.3', $packages));
        $this->assertSame(['flarum/core' => '^2.1.0-RC1', 'fof/pwa' => '^2.0@RC'], CorePrerelease::requirements($json, '2.1.0-RC1', ['flarum/core', 'fof/pwa']));
    }

    /** The plan step writes them into composer.json, through the same path as a raised pin, so Undo puts them back. */
    public function test_the_plan_step_writes_the_prerelease_requirements(): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => ['flarum/core' => '^2.0', 'fof/pwa' => '^2.0'], 'prefer-stable' => true]));
        $composer = new ComposerRunner(EnglishTranslator::make(), $this->dir, __FILE__, $this->dir.'/home');
        $run = Fakes::run($this->dir, $composer, ['flarum/core', 'fof/pwa'], repin: CorePrerelease::requirements(
            json_decode((string) file_get_contents($this->dir.'/composer.json'), true), 'v2.1.0-beta.3', ['flarum/core', 'fof/pwa']
        ), installPath: $this->dir);

        (new Planner($run, Fakes::fetcher()))->editRequirements();
        $json = json_decode((string) file_get_contents($this->dir.'/composer.json'), true);

        $this->assertSame(['flarum/core' => '^2.1.0-beta.3', 'fof/pwa' => '^2.0@beta'], $json['require']);
        $this->assertTrue($json['prefer-stable'], 'The forum\'s own stability settings are never changed.');
    }

    /** The start reads the pre-release from the check, adds what it refuses and the hand-over, and its requirements. */
    public function test_the_start_takes_the_prerelease_from_the_check(): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['require' => ['flarum/core' => '^2.0', 'fof/pwa' => '^2.0', HandOver::MILLWRIGHT => '^1.25']]));
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => [
            ['name' => 'flarum/core', 'version' => 'v2.0.2'],
            ['name' => 'fof/pwa', 'version' => '2.0.1'],
            ['name' => HandOver::MILLWRIGHT, 'version' => 'v1.26.0'],
        ]]));
        mkdir($this->dir.'/millwright');
        file_put_contents($this->dir.'/millwright/updates.json', json_encode([
            'checkedAt' => time(), 'rules' => UpdateCheck::RULES, 'uncheckable' => [], 'tracking' => [], 'updates' => [],
            'corePrerelease' => ['from' => 'v2.0.2', 'to' => 'v2.1.0-beta.3', 'conflict' => ['fof/pwa' => '<2.1.0'], 'releasedWith' => []],
        ]));

        [$packages, $handOver, $requirements] = $this->coreUpdate(['flarum/core'], ['prerelease' => true, 'handOver' => true]);

        $this->assertSame(['flarum/core', 'fof/pwa', HandOver::EXTENSION_MANAGER, HandOver::MILLWRIGHT], $packages);
        $this->assertSame('v2.1.0-beta.3', $handOver);
        $this->assertSame(['flarum/core' => '^2.1.0-beta.3', 'fof/pwa' => '^2.0@beta'], $requirements);

        // Without the flag the stable path is unchanged: nothing stable is on offer, so nothing is added.
        $this->assertSame([['flarum/core'], '', null], $this->coreUpdate(['flarum/core'], ['handOver' => true]));
    }

    /** @return array{0: list<string>, 1: string, 2: array<string,string>|null} */
    private function coreUpdate(array $packages, array $body): array
    {
        $reflection = new ReflectionClass(StartController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('paths')->setValue($controller, new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir, 'vendor' => $this->dir]));
        $reflection->getProperty('updates')->setValue($controller, new UpdateCheck(StorageDir::of($this->dir).'/updates.json'));
        $reflection->getProperty('translator')->setValue($controller, EnglishTranslator::make());

        return $reflection->getMethod('coreUpdate')->invoke($controller, $packages, $body);
    }
}
