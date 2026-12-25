<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Api\Controller\StartController;
use ErnestDefoe\Millwright\Apply\Tree;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Plan\CoreUpgrade;
use ErnestDefoe\Millwright\Plan\HandOver;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Tests\unit\Fakes;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use ErnestDefoe\Millwright\Work\Planner;
use ErnestDefoe\Millwright\Work\UpdateCheck;
use ErnestDefoe\Millwright\Work\WorkDir;
use Flarum\Foundation\Paths;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * "Update Flarum" to 2.1 plans the whole move itself: what the new core refuses
 * (fof/pwa below 2.1.0) comes along, and with the admin's yes Millwright hands
 * over to Flarum's Extension Manager in the same resolve. Before this, the
 * button failed at its plan step and the hand-over needed composer.json edited
 * by hand (2.1.0-beta.3 rehearsal, 2026-12-05).
 */
class CoreHandOverPlanTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-handover-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/millwright', 0775, true);
    }

    protected function tearDown(): void
    {
        Tree::delete($this->dir);
    }

    public function test_updating_flarum_to_2_1_or_one_of_its_betas_hands_over(): void
    {
        $lock = [['name' => 'flarum/core', 'version' => 'v2.0.2'], ['name' => HandOver::MILLWRIGHT, 'version' => 'v1.25.13']];

        $this->assertTrue(HandOver::due($lock, 'v2.1.0-beta.3'));
        $this->assertTrue(HandOver::due($lock, '2.1.0'));
        $this->assertFalse(HandOver::due($lock, 'v2.0.3'));
        $this->assertFalse(HandOver::due(array_merge($lock, [['name' => HandOver::EXTENSION_MANAGER, 'version' => 'v2.1.0']]), '2.1.0'), 'already handed over');
        $this->assertFalse(HandOver::due([$lock[0]], '2.1.0'), 'nothing to hand over from');
        $this->assertFalse(HandOver::due($lock, 'not a version'));
    }

    /* Flarum 2.0's own Extension Manager beside Millwright: "Update Flarum" moved Flarum and left both (Claudius, discuss d/40745). */
    public function test_an_extension_manager_older_than_2_1_is_still_handed_over(): void
    {
        $lock = [['name' => 'flarum/core', 'version' => 'v2.0.2'], ['name' => HandOver::MILLWRIGHT, 'version' => 'v1.26.6']];
        $with = fn (string $version) => array_merge($lock, [['name' => HandOver::EXTENSION_MANAGER, 'version' => $version]]);

        $this->assertTrue(HandOver::due($with('v2.0.1'), '2.1.0'));
        $this->assertTrue(HandOver::due($with('v2.0.1'), 'v2.1.0-beta.5'));
        $this->assertFalse(HandOver::due($with('v2.1.0-beta.5'), '2.1.0'), 'a 2.1 pre-release is the new one');
        $this->assertFalse(HandOver::due($with('2.x-dev'), '2.1.0'));
        $this->assertFalse(HandOver::due($with('dev-main'), '2.1.0'), 'an unreadable version is not counted as old');
        $this->assertFalse(HandOver::due($with('v2.0.1'), '2.0.3'), 'not before Flarum 2.1');
    }

    /* A forum already on Flarum 2.1 with Millwright still there: due at the version it runs. */
    public function test_a_forum_already_on_2_1_is_due_at_its_own_version(): void
    {
        $lock = [['name' => 'flarum/core', 'version' => 'v2.1.0'], ['name' => HandOver::MILLWRIGHT, 'version' => 'v1.26.6']];

        $this->assertTrue(HandOver::due($lock, CoreUpgrade::installedCore($lock)));
        $this->assertTrue(HandOver::due(array_merge($lock, [['name' => HandOver::EXTENSION_MANAGER, 'version' => 'v2.0.1']]), 'v2.1.0'));
        $this->assertSame('v2.1.0', HandOver::dueNow($lock));
        $this->assertNull(HandOver::dueNow([['name' => 'flarum/core', 'version' => 'v2.0.2'], $lock[1]]), 'Flarum 2.0: the hand-over rides with "Update Flarum"');
        $this->assertNull(HandOver::dueNow(array_merge($lock, [['name' => HandOver::EXTENSION_MANAGER, 'version' => 'v2.1.0']])));
    }

    public function test_the_extension_manager_is_required_at_the_targets_own_line(): void
    {
        $this->assertSame('^2.1.0-beta.3', HandOver::requirement('v2.1.0-beta.3'));
        $this->assertSame('^2.1', HandOver::requirement('2.1.0'));
        $this->assertSame('^2.2', HandOver::requirement('v2.2.1'));
    }

    public function test_the_plan_step_requires_the_extension_manager_and_removes_millwright_only_when_agreed(): void
    {
        $json = ['require' => ['flarum/core' => '^2.0', HandOver::MILLWRIGHT => '^1.25', 'fof/pwa' => '^2.0']];

        $this->assertSame(['flarum/core' => '^2.0', 'fof/pwa' => '^2.0', HandOver::EXTENSION_MANAGER => '^2.1'], $this->plan($json, '2.1.0')['require']);
        $this->assertSame($json['require'], $this->plan($json, '')['require'], 'no yes, no edit');
    }

    public function test_an_extension_manager_requirement_is_kept_only_when_it_admits_the_target(): void
    {
        $require = fn (string $constraint, string $target) => HandOver::edit(['require' => [HandOver::MILLWRIGHT => '*', HandOver::EXTENSION_MANAGER => $constraint]], $target)['require'];

        $this->assertSame([HandOver::EXTENSION_MANAGER => '*'], $require('*', '2.1.0'));
        $this->assertSame([HandOver::EXTENSION_MANAGER => '^2.0'], $require('^2.0', '2.1.0'));
        $this->assertSame([HandOver::EXTENSION_MANAGER => '^2.1'], $require('2.0.1', '2.1.0'), 'an exact pin fails the resolve');
        $this->assertSame([HandOver::EXTENSION_MANAGER => '^2.1'], $require('~2.0.0', '2.1.0'));
        $this->assertSame([HandOver::EXTENSION_MANAGER => '^2.1'], $require('v2.0.1@beta', 'v2.1.0'));
        $this->assertSame([HandOver::EXTENSION_MANAGER => '^2.1'], $require('not a constraint', '2.1.0'));
        $this->assertSame([HandOver::EXTENSION_MANAGER => '^2.1.0-beta.5'], $require('*', 'v2.1.0-beta.5'), 'only its own constraint picks a beta');
    }

    public function test_the_agreement_survives_being_written_down_and_reaches_the_steps(): void
    {
        (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-test'))->create()->remember(['flarum/core'], 'update', [], [], 'v2.1.0');
        (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-old'))->create()->remember(['flarum/core']);

        $this->assertSame('v2.1.0', (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-test'))->handOver());
        $this->assertSame('', (new WorkDir(EnglishTranslator::make(), $this->dir, 'r-old'))->handOver());
        $this->assertStringContainsString('$workDir->handOver()', (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerStepsFactory.php'));
    }

    public function test_what_the_new_core_refuses_is_found_on_the_installed_version(): void
    {
        $lock = [['name' => 'fof/pwa', 'version' => '2.0.1'], ['name' => 'acme/fine', 'version' => '3.0.0']];

        $this->assertSame(['fof/pwa' => '<2.1.0'], CoreUpgrade::conflicting($lock, ['fof/pwa' => '<2.1.0', 'acme/fine' => '<2.0']));
        $this->assertSame([], CoreUpgrade::conflicting([['name' => 'fof/pwa', 'version' => '2.1.0']], ['fof/pwa' => '<2.1.0']));
    }

    public function test_the_preflight_never_calls_a_refused_extension_ready(): void
    {
        $pwa = ['name' => 'fof/pwa', 'version' => '2.0.1', 'type' => 'flarum-extension', 'require' => ['flarum/core' => '^2.0']];

        $r = (new CoreUpgrade())->preflight([$pwa], '2.1.0', ['fof/pwa' => '<2.1.0']);

        $this->assertSame(['fof/pwa'], $r['pending'], 'asked about, so a release outside the conflict comes along');
        $this->assertSame('<2.1.0', $r['verdicts'][0]['conflict']);
        $this->assertSame('ready', (new CoreUpgrade())->preflight([$pwa], '2.1.0')['verdicts'][0]['state']);
    }

    public function test_the_update_check_keeps_the_new_cores_conflicts(): void
    {
        $check = new UpdateCheck($this->dir.'/updates.json');
        $versions = $check->remember('flarum/core', [
            ['version' => 'v2.1.0', 'conflict' => ['fof/pwa' => '<2.1.0']],
            ['version' => 'v2.0.2', 'conflict' => '__unset'],
        ]);

        $result = $check->refresh(['flarum/core' => 'v2.0.2'], fn () => $versions);

        $this->assertSame(['fof/pwa' => '<2.1.0'], $result['updates']['flarum/core']['conflict']);
    }

    public function test_the_start_adds_what_the_core_refuses_and_with_a_yes_the_hand_over(): void
    {
        file_put_contents($this->dir.'/composer.lock', json_encode(['packages' => [
            ['name' => 'flarum/core', 'version' => 'v2.0.2'],
            ['name' => 'fof/pwa', 'version' => '2.0.1'],
            ['name' => HandOver::MILLWRIGHT, 'version' => 'v1.25.13'],
        ]]));
        file_put_contents($this->dir.'/millwright/updates.json', json_encode([
            'checkedAt' => time(), 'rules' => UpdateCheck::RULES, 'uncheckable' => [], 'tracking' => [],
            'updates' => ['flarum/core' => ['from' => 'v2.0.2', 'to' => 'v2.1.0', 'conflict' => ['fof/pwa' => '<2.1.0'], 'releasedWith' => []]],
        ]));

        $this->assertSame([['flarum/core', 'fof/pwa', HandOver::EXTENSION_MANAGER, HandOver::MILLWRIGHT], 'v2.1.0', null], $this->coreUpdate(['flarum/core'], ['handOver' => true]));
        $this->assertSame([['flarum/core', 'fof/pwa'], '', null], $this->coreUpdate(['flarum/core'], []));
    }

    /** @return array<string,mixed> composer.json as the plan step leaves it */
    private function plan(array $json, string $handOver): array
    {
        file_put_contents($this->dir.'/composer.json', json_encode($json));
        $composer = new ComposerRunner(EnglishTranslator::make(), $this->dir, __FILE__, $this->dir.'/home');
        (new Planner(Fakes::run($this->dir, $composer, ['flarum/core'], installPath: $this->dir, handOver: $handOver), Fakes::fetcher()))->editRequirements();

        return json_decode((string) file_get_contents($this->dir.'/composer.json'), true);
    }

    private function coreUpdate(array $packages, array $body): array
    {
        $reflection = new ReflectionClass(StartController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('paths')->setValue($controller, new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir, 'vendor' => $this->dir]));
        $reflection->getProperty('updates')->setValue($controller, new UpdateCheck(StorageDir::of($this->dir).'/updates.json'));

        return $reflection->getMethod('coreUpdate')->invoke($controller, $packages, $body);
    }
}
