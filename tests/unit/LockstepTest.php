<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Rollback;
use ErnestDefoe\Millwright\Apply\SwapFinisher;
use ErnestDefoe\Millwright\Apply\Swapper;
use ErnestDefoe\Millwright\Host\PhpBinary;
use ErnestDefoe\Millwright\Plan\Change;
use ErnestDefoe\Millwright\Plan\Lockstep;
use ErnestDefoe\Millwright\Run\Reverted;
use ErnestDefoe\Millwright\Run\Run;
use ErnestDefoe\Millwright\Run\StoppedBeforeChange;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Tests\unit\Fakes;
use ErnestDefoe\Millwright\Tests\unit\Unreached;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use ErnestDefoe\Millwright\Work\ComposerSteps;
use ErnestDefoe\Millwright\Work\Registrar;
use PHPUnit\Framework\TestCase;

/**
 * edonline, 2026-12-17 (run r20261217-182621-9a84b6): an update from the admin
 * panel moved 18 of the 23 illuminate/* packages 13.46 → 13.48 and left
 * config, hashing, mail, translation and validation behind. The next php-fpm
 * restart would have loaded the mix, a known 500 on every page.
 */
class LockstepTest extends TestCase
{
    private string $dir;

    private string|false $composerAuth = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-lockstep-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/project', 0775, true);
        mkdir($this->dir.'/work', 0775, true);
        mkdir($this->dir.'/home', 0775, true);

        $this->composerAuth = getenv('COMPOSER_AUTH');
        putenv('COMPOSER_AUTH');
        unset($_SERVER['COMPOSER_AUTH'], $_ENV['COMPOSER_AUTH']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));

        if ($this->composerAuth !== false) {
            putenv('COMPOSER_AUTH='.$this->composerAuth);
            $_SERVER['COMPOSER_AUTH'] = $this->composerAuth;
        }
    }

    /**
     * The reproduction: acme/ext 1.1 needs illuminate/queue 13.48, `-w` lets
     * queue's own dependency (support) follow, and config, which nothing
     * asked about, stays on 13.46. Millwright now widens the update to every
     * installed illuminate/* package, as `composer update 'illuminate/*' -w` would.
     */
    public function test_an_update_that_moves_one_illuminate_package_moves_them_all(): void
    {
        $this->project();

        $note = $this->steps(['acme/ext'])->doItem('plan', 'work out what changes', new Run('r1'));

        $locked = $this->locked();
        $this->assertSame('1.1.0', $locked['acme/ext']);
        $this->assertSame(
            ['illuminate/config' => '13.48.0', 'illuminate/queue' => '13.48.0', 'illuminate/support' => '13.48.0'],
            array_intersect_key($locked, array_flip(['illuminate/config', 'illuminate/queue', 'illuminate/support']))
        );
        $this->assertStringContainsString('illuminate/config', $this->planned(), 'The plan carries the package that would have been left behind.');
        $this->assertStringContainsString('kept on one version', $note);
    }

    /** Proof that Composer on its own leaves the family split here: what the widening fixes. */
    public function test_composer_alone_splits_the_family(): void
    {
        $this->project();

        $php = new PhpBinary(EnglishTranslator::make(), PHP_BINARY, null, '', null, PHP_BINARY, 'cli', 'proc_open');
        $runner = (new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php);
        $result = $runner->run(['update', 'acme/ext', '--with-dependencies', '--no-install']);

        $this->assertSame(0, $result['code'], $result['output']);
        $this->assertNotSame([], Lockstep::mixed($this->json('project/composer.lock')));
    }

    /** An update that moves no illuminate package does not touch them, even on a forum already mixed. */
    public function test_an_update_that_leaves_illuminate_alone_does_not_widen(): void
    {
        $this->project(alreadyMixed: true);

        $this->steps(['acme/other'])->doItem('plan', 'work out what changes', new Run('r1'));

        $locked = $this->locked();
        $this->assertSame('1.1.0', $locked['acme/other']);
        $this->assertSame('13.46.0', $locked['illuminate/config'], 'Nothing asked for illuminate; it stays as the admin left it.');
        $this->assertStringNotContainsString('illuminate', $this->planned());
    }

    /**
     * When even the widened resolve cannot agree (here config is pinned by
     * the forum's own composer.json), the run stops before anything moves and
     * composer.json and the lock are the forum's own again.
     */
    public function test_a_family_that_cannot_agree_stops_the_run_before_anything_moves(): void
    {
        $this->project(pinConfig: true);
        $lockBefore = (string) file_get_contents($this->dir.'/project/composer.lock');
        $jsonBefore = (string) file_get_contents($this->dir.'/project/composer.json');

        try {
            $this->steps(['acme/ext'])->doItem('plan', 'work out what changes', new Run('r1'));

            throw new Unreached('A plan that splits illuminate/* went ahead.');
        } catch (StoppedBeforeChange $e) {
            $this->assertStringContainsString('illuminate/*', $e->getMessage());
            $this->assertStringContainsString('13.46.0: illuminate/config', $e->getMessage());
        }

        $this->assertSame($lockBefore, file_get_contents($this->dir.'/project/composer.lock'));
        $this->assertSame($jsonBefore, file_get_contents($this->dir.'/project/composer.json'));
    }

    /**
     * The second guard, after the swap and before the forum reopens: a plan
     * made by older code (or a lock changed underneath the run) that would
     * leave the family split on disk is put back with Millwright's own undo.
     */
    public function test_a_swap_that_leaves_the_family_split_is_put_back(): void
    {
        $vendor = $this->dir.'/project/vendor';
        mkdir($vendor.'/composer', 0775, true);
        file_put_contents($vendor.'/composer/installed.json', json_encode(['packages' => [
            ['name' => 'illuminate/config', 'version' => 'v13.46.0'],
            ['name' => 'illuminate/queue', 'version' => 'v13.48.0'],
        ]]));
        $plan = [new Change(Change::REPLACE, 'illuminate/queue', 'v13.46.0', 'v13.48.0')];
        $putBack = [];

        $finisher = new class(EnglishTranslator::make(), $this->dir, $vendor, $putBack) extends SwapFinisher {
            /** @param list<string> $putBack */
            public function __construct(\Flarum\Locale\TranslatorInterface $t, string $dir, string $vendor, public array &$putBack)
            {
                $r = new \ReflectionClass(Swapper::class);
                $registrar = new class($t, $dir.'/project', $dir.'/work', new ComposerRunner($t, $dir.'/project')) extends Registrar {
                    public function isRegistered(): bool
                    {
                        return true;
                    }
                };
                parent::__construct(
                    $t,
                    $r->newInstanceWithoutConstructor(),
                    $registrar,
                    (new \ReflectionClass(Rollback::class))->newInstanceWithoutConstructor(),
                    $vendor,
                    $dir.'/work',
                );
            }

            public function putBack(array $plan, ?\Closure $done = null): array
            {
                $this->putBack[] = 'put back';

                return ['illuminate/queue'];
            }
        };

        try {
            $finisher->finishOrPutBack($plan);

            throw new Unreached('A split illuminate/* family reopened the forum.');
        } catch (Reverted $e) {
            $this->assertStringContainsString('13.46.0: illuminate/config', $e->getMessage());
            $this->assertSame(['illuminate/queue'], $e->undone);
        }

        $this->assertSame(['put back'], $finisher->putBack);
    }

    public function test_it_reads_mixes_and_agreement(): void
    {
        $agree = ['packages' => [
            ['name' => 'illuminate/a', 'version' => 'v13.48.0'],
            ['name' => 'illuminate/b', 'version' => '13.48.0'],
            ['name' => 'symfony/console', 'version' => 'v7.3.0'],
            ['name' => 'symfony/mime', 'version' => 'v7.2.0'],
        ]];
        $this->assertSame([], Lockstep::mixed($agree), 'A v prefix is the same version; symfony/* may mix.');

        $mixed = ['packages' => [['name' => 'illuminate/a', 'version' => 'v13.48.0']], 'packages-dev' => [['name' => 'illuminate/b', 'version' => 'v13.46.0']]];
        $this->assertSame(['illuminate/a' => 'v13.48.0', 'illuminate/b' => 'v13.46.0'], Lockstep::mixed($mixed));
        $this->assertSame(['illuminate/a' => 'v13.48.0', 'illuminate/b' => 'v13.46.0'], Lockstep::mixed($mixed['packages'] + [1 => $mixed['packages-dev'][0]]), 'Composer 1 installed.json is a bare list.');

        $this->assertTrue(Lockstep::moved([new Change(Change::REPLACE, 'illuminate/a', '1', '2')]));
        $this->assertTrue(Lockstep::moved([new Change(Change::ADD, 'illuminate/a', null, '2')]));
        $this->assertFalse(Lockstep::moved([new Change(Change::REMOVE, 'illuminate/a', '1', null), new Change(Change::REPLACE, 'symfony/a', '1', '2')]));
    }

    /**
     * illuminate/{config,queue,support} at 13.46.0 with 13.48.0 out; acme/ext
     * 1.1.0 needs queue ^13.48; acme/other 1.1.0 needs nothing new.
     */
    private function project(bool $alreadyMixed = false, bool $pinConfig = false): void
    {
        $dist = $this->dir.'/empty.zip';
        $zip = new \ZipArchive();
        $zip->open($dist, \ZipArchive::CREATE);
        $zip->addFromString('README', 'fixture');
        $zip->close();

        $package = fn (string $name, string $version, array $require = []) => ['name' => $name, 'version' => $version, 'type' => 'library', 'require' => (object) $require, 'dist' => ['type' => 'zip', 'url' => $dist]];
        $support = ['illuminate/support' => '^13.0'];

        $available = [
            $package('illuminate/support', '13.46.0'), $package('illuminate/support', '13.48.0'),
            $package('illuminate/config', '13.46.0', $support), $package('illuminate/config', '13.48.0', $support),
            $package('illuminate/queue', '13.46.0', $support), $package('illuminate/queue', '13.48.0', $support),
            $package('acme/ext', '1.0.0', ['illuminate/queue' => '^13.0']), $package('acme/ext', '1.1.0', ['illuminate/queue' => '^13.48']),
            $package('acme/other', '1.0.0'), $package('acme/other', '1.1.0'),
        ];

        $this->writeJson('project/composer.json', [
            'require' => ['acme/ext' => '^1.0', 'acme/other' => '^1.0', 'illuminate/config' => $pinConfig ? '13.46.0' : '^13.0'],
            'minimum-stability' => 'stable',
            'repositories' => [['type' => 'package', 'package' => $available], ['packagist.org' => false]],
            'config' => ['secure-http' => false],
        ]);
        $this->writeJson('project/composer.lock', ['packages' => [
            $package('acme/ext', '1.0.0', ['illuminate/queue' => '^13.0']),
            $package('acme/other', '1.0.0'),
            $package('illuminate/config', '13.46.0', $support),
            $package('illuminate/queue', $alreadyMixed ? '13.48.0' : '13.46.0', $support),
            $package('illuminate/support', $alreadyMixed ? '13.48.0' : '13.46.0'),
        ], 'packages-dev' => []]);
    }

    /** @param list<string> $requested */
    private function steps(array $requested): ComposerSteps
    {
        $php = new PhpBinary(EnglishTranslator::make(), PHP_BINARY, null, '', null, PHP_BINARY, 'cli', 'proc_open');
        $runner = (new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php);

        return Fakes::steps(Fakes::run($this->dir, $runner, $requested, 'update'));
    }

    /** @return array<string,string> */
    private function locked(): array
    {
        return array_column($this->json('project/composer.lock')['packages'], 'version', 'name');
    }

    private function planned(): string
    {
        return implode(',', array_column($this->json('work/plan.json')['changes'], 'package'));
    }

    /** @return array<string,mixed> */
    private function json(string $relative): array
    {
        return (array) json_decode((string) file_get_contents($this->dir.'/'.$relative), true);
    }

    private function writeJson(string $relative, array $data): void
    {
        file_put_contents($this->dir.'/'.$relative, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
