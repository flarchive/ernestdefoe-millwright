<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Tests\unit\Fakes;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use ErnestDefoe\Millwright\Work\HandOverFinish;
use Flarum\Foundation\Paths;
use GuzzleHttp\Client;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as Cache;
use PHPUnit\Framework\TestCase;

/**
 * A hand-over finishes in its swap step, so it never waits on the admin page
 * (dev and rehearse21, 2026-12-06: a closed tab left the run in finalise for good).
 */
class HandOverFinishTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-hof-'.bin2hex(random_bytes(6));
        foreach (['project/vendor/fof/pwa/assets/icons', 'project/public/assets/extensions', 'project/storage/formatter', 'project/storage/views', 'work'] as $d) {
            mkdir($this->dir.'/'.$d, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /** Once finished there, finalise has nothing left: the run ends in the same call (StepRunner). */
    public function test_a_finished_hand_over_leaves_nothing_to_finalise(): void
    {
        $steps = Fakes::steps($this->context());
        StateFile::write($this->dir.'/work/plan.json', ['changes' => [['op' => 'replace', 'package' => 'flarum/core', 'from' => 'v2.0.2', 'to' => 'v2.1.0-beta.3']]]);
        $run = \ErnestDefoe\Millwright\Run\Run::start('r1', time());

        $this->assertNotSame([], $steps->itemsFor('finalise', $run), 'an ordinary run finalises');

        StateFile::write($this->dir.'/work/'.HandOverFinish::MARKER, ['finished' => time()]);
        $this->assertSame([], $steps->itemsFor('finalise', $run));
    }

    /**
     * Where no process can be started, everything after the updater's migrate is done on disk, with no old
     * code compiling anything: the changed extensions' assets copied, the caches emptied, and the bundle
     * manifest removed so the next request compiles every bundle on the new code.
     */
    public function test_without_processes_it_finishes_on_disk(): void
    {
        $p = $this->dir.'/project';
        file_put_contents("$p/vendor/fof/pwa/assets/icons/192.png", 'png');
        file_put_contents("$p/storage/formatter/formatter.bin", 'old');
        file_put_contents("$p/storage/views/x.php", 'old');
        file_put_contents("$p/public/assets/rev-manifest.json", '{"admin.js":"abc"}');
        StateFile::write($this->dir.'/work/plan.json', ['changes' => [['op' => 'replace', 'package' => 'fof/pwa', 'from' => '2.0.1', 'to' => '2.1.0-beta.2']]]);

        $run = $this->context();
        $cache = new Repository(new ArrayStore());
        $cache->forever('flarum.formatter', 'stale');
        $run->forum->container->instance(Paths::class, new Paths(['base' => $p, 'public' => "$p/public", 'storage' => "$p/storage", 'vendor' => "$p/vendor"]));
        $run->forum->container->instance(Cache::class, $cache);

        $finish = new class($run, new Client()) extends HandOverFinish {
            public bool $migrated = false;

            protected function migrateThroughUpdater(): void
            {
                $this->migrated = true;
            }
        };
        (fn () => $this->onDisk())->call($finish);

        $this->assertTrue($finish->migrated);
        $this->assertFileExists("$p/public/assets/extensions/fof-pwa/icons/192.png");
        $this->assertNull($cache->get('flarum.formatter'));
        $this->assertSame([], glob("$p/storage/formatter/*"));
        $this->assertSame([], glob("$p/storage/views/*"));
        $this->assertFileDoesNotExist("$p/public/assets/rev-manifest.json");
    }

    /**
     * "Your forum is working" only when its pages can be built on the new Flarum: a bundle missing from the
     * manifest after the rebuild means a stylesheet or script failed to compile (irmmr/flarum-ext-rtl on 2.1),
     * and the hand-over must throw so the bridge puts everything back.
     */
    public function test_a_hand_over_never_finishes_over_pages_that_cannot_be_built(): void
    {
        $p = $this->dir.'/project';
        $run = $this->context();
        $run->forum->container->instance(Paths::class, new Paths(['base' => $p, 'public' => "$p/public", 'storage' => "$p/storage", 'vendor' => "$p/vendor"]));
        $finish = new HandOverFinish($run, new Client());
        $all = $run->composer->processes() ? ['forum.js', 'forum.css', 'admin.js', 'admin.css'] : ['forum.js', 'forum.css'];

        file_put_contents("$p/public/assets/rev-manifest.json", json_encode(array_fill_keys($all, 'abc')));
        (fn () => $this->assertFrontendBuilds())->call($finish);

        file_put_contents("$p/public/assets/rev-manifest.json", json_encode(['forum.js' => 'abc']));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('forum.css');
        (fn () => $this->assertFrontendBuilds())->call($finish);
    }

    /** Wired: the finish runs inside the core bridge, whose failure path puts everything back. */
    public function test_the_hand_over_finishes_inside_the_bridge(): void
    {
        $steps = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerSteps.php');
        $bridge = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/Finaliser.php');

        $this->assertStringContainsString('return $this->finaliser->bridgeCore($handOverNotes, ', $steps);
        $this->assertMatchesRegularExpression('/try \{[\s\S]*?\$inside\(\)[\s\S]*?\} catch \(Throwable \$e\)/', $bridge);
        $finish = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/HandOverFinish.php');
        $this->assertMatchesRegularExpression('/\$this->assertFrontendBuilds\(\);[\s\S]*?self::MARKER/', $finish, 'checked before it is marked finished');
    }

    /** Wired: the swap stops before anything moves when an extension would break on the new Flarum. */
    public function test_the_swap_checks_subclasses_before_anything_moves(): void
    {
        $steps = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerSteps.php');

        $this->assertMatchesRegularExpression('/\$this->refuseBrokenSubclasses\(\$plan\);\s*\$this->planner->editRequirements\(\);[\s\S]*Swapping::begin/', $steps);
        $this->assertMatchesRegularExpression('/\$this->planner->startFromSaved\(\);[\s\S]{0,40}\$first = \$broken\[0\];[\s\S]*throw new StoppedBeforeChange/', $steps);
    }

    /** Wired: the hand-over's swap step finishes the run before it returns. */
    public function test_the_hand_over_swap_step_finishes_the_run(): void
    {
        $steps = (string) file_get_contents(dirname(__DIR__, 2).'/src/Work/ComposerSteps.php');

        $this->assertMatchesRegularExpression('/HandOver::enabled\([\s\S]*handed_over[\s\S]*\$this->finaliser->finishHandOver\(\)/', $steps);
    }

    private function context(): \ErnestDefoe\Millwright\Work\RunContext
    {
        return Fakes::run($this->dir, new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'), ['flarum/core'], installPath: $this->dir.'/project', vendorPath: $this->dir.'/project/vendor');
    }
}
