<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * A run that hands over to Flarum's Extension Manager removes Millwright's own
 * files while the run's process still has the core database step, Restore and
 * the failure paths ahead of it (2.1.0-beta.3 rehearsal: Work\FlarumCommand
 * "not found" and the whole update rolled back). Preload must leave every class
 * usable after the package directory is gone.
 */
class PreloadTest extends TestCase
{
    public function test_every_class_is_still_usable_after_the_package_directory_is_removed(): void
    {
        $copy = sys_get_temp_dir().'/mw-preload-'.bin2hex(random_bytes(4));
        exec('cp -R '.escapeshellarg(dirname(__DIR__, 2).'/src').' '.escapeshellarg($copy));

        $script = <<<'PHP'
            [$autoload, $copy] = array_slice($argv, 1);
            $loader = require $autoload;
            // The package as installed: its classes come from this folder only.
            $loader->setPsr4('ErnestDefoe\\Millwright\\', [$copy]);

            ErnestDefoe\Millwright\Apply\SwapFinisher::preload();
            exec('rm -rf '.escapeshellarg($copy));

            $missing = [];
            foreach (['Work\\FlarumCommand', 'Work\\StaleCache', 'Work\\ComposerSteps', 'Apply\\Restore', 'Work\\MigrationLedger', 'Host\\FlarumUpdater', 'Run\\Reverted'] as $class) {
                if (! class_exists('ErnestDefoe\\Millwright\\'.$class, false)) {
                    $missing[] = $class;
                }
            }
            echo $missing === [] ? 'all loaded' : 'missing: '.implode(', ', $missing);
            PHP;

        exec('php -r '.escapeshellarg($script).' '.escapeshellarg(dirname(__DIR__, 2).'/vendor/autoload.php').' '.escapeshellarg($copy).' 2>&1', $out);
        exec('rm -rf '.escapeshellarg($copy));

        $this->assertSame(['all loaded'], $out);
    }
}
