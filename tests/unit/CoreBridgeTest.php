<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Applier;
use ErnestDefoe\Millwright\Apply\Journal;
use ErnestDefoe\Millwright\Apply\Tree;
use ErnestDefoe\Millwright\Host\PhpBinary;
use ErnestDefoe\Millwright\Tests\unit\EnglishTranslator;
use ErnestDefoe\Millwright\Work\ComposerRunner;
use ErnestDefoe\Millwright\Work\ComposerSteps;
use ErnestDefoe\Millwright\Work\Fetcher;
use ErnestDefoe\Millwright\Work\MigrationLedger;
use Flarum\Extension\ExtensionManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Flarum's nightly build already says 2.0.0, and so does the 2.0.0 release
 * it becomes. Moving a forum from one to the other moves flarum/core without
 * moving the version, so nothing puts the forum behind "Update Flarum" and
 * there is nothing to bridge. The bridge used to demand that migrate change
 * the recorded version, and undid every such update as a failure.
 */
class CoreBridgeTest extends TestCase
{
    private string $dir;

    private ?Container $previous;

    private ?SettingsRepositoryInterface $settings = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-bridge-'.bin2hex(random_bytes(4));
        mkdir($this->dir.'/project/vendor/flarum/core/src/Foundation', 0775, true);
        mkdir($this->dir.'/work', 0775, true);
        $this->previous = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
        Tree::delete($this->dir);
    }

    public function test_a_core_that_keeps_its_version_is_left_to_the_migrations_step(): void
    {
        $this->forum(recorded: '2.0.0', onDisk: '2.0.0');

        $this->assertStringContainsString('still records 2.0.0', $this->bridge());
    }

    public function test_a_core_with_a_new_version_is_still_bridged(): void
    {
        // Bridging runs `flarum migrate`, which this bare project cannot: the
        // attempt is what proves the new version was not waved through.
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('its database could not be');
        $this->bridge();
    }

    public function test_a_failed_bridge_puts_the_enabled_extensions_back(): void
    {
        // Flarum 2.1's migrate re-saves the list without an extension whose files
        // are away mid-swap: here the first read stands in for that re-save.
        $this->settings = new MigrateDropsMissing(['extensions_enabled' => '["ernestdefoe-millwright","flarum-tags"]'], '["flarum-tags"]');
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');

        try {
            $this->bridge();
            $this->fail('the bridge cannot migrate this bare project');
        } catch (RuntimeException) {
        }

        $this->assertSame('["ernestdefoe-millwright","flarum-tags"]', $this->settings->get('extensions_enabled'));
    }

    public function test_a_failed_bridge_records_the_migrations_it_did_run_so_restore_reverses_them(): void
    {
        $this->settings = new MigrateDropsMissing(['extensions_enabled' => '[]'], null, function () {
            Container::getInstance()->make(ConnectionInterface::class)->table('migrations')->insert(['migration' => '2026_07_23_000000_add_email_bounce_to_users', 'extension' => null]);
        });
        $this->forum(recorded: '2.0.0-rc.8', onDisk: '2.0.0');
        Container::getInstance()->instance(ExtensionManager::class, $this->createMock(ExtensionManager::class));

        try {
            $this->bridge();
            $this->fail('the bridge cannot migrate this bare project');
        } catch (RuntimeException) {
        }

        $this->assertSame([['migration' => '2026_07_23_000000_add_email_bounce_to_users', 'extension' => null]], (new MigrationLedger(EnglishTranslator::make(), $this->dir.'/work'))->ran());
    }

    private function forum(string $recorded, string $onDisk): void
    {
        file_put_contents(
            $this->dir.'/project/vendor/flarum/core/src/Foundation/Application.php',
            "<?php\n\nnamespace Flarum\\Foundation;\n\nclass Application\n{\n    public const VERSION = '$onDisk';\n}\n"
        );

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $db = $capsule->getConnection();
        $db->getSchemaBuilder()->create('settings', function ($table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
        $db->table('settings')->insert(['key' => 'version', 'value' => $recorded]);
        $db->getSchemaBuilder()->create('migrations', function ($table) {
            $table->string('migration');
            $table->string('extension')->nullable();
        });

        $container = new Container();
        $container->instance(ConnectionInterface::class, $db);
        $container->instance(SettingsRepositoryInterface::class, $this->settings ??= new MigrateDropsMissing([]));
        Container::setInstance($container);
    }

    private function bridge(): string
    {
        $journal = new Journal(EnglishTranslator::make(), $this->dir.'/work/journal.jsonl');
        $php = new PhpBinary(EnglishTranslator::make(), PHP_BINARY, null, '', null, PHP_BINARY, 'cli', '');

        $steps = new ComposerSteps(
            EnglishTranslator::make(),
            $this->dir.'/project',
            $this->dir.'/work',
            (new ComposerRunner(EnglishTranslator::make(), $this->dir.'/project', __FILE__, $this->dir.'/home'))->withPhp($php),
            new Fetcher(EnglishTranslator::make(), new \GuzzleHttp\Client(), $this->dir.'/work/staging'),
            new Applier(EnglishTranslator::make(), $this->dir.'/project/vendor', $this->dir.'/work/staging', $this->dir.'/work/trash', $journal),
            $journal,
            vendorPath: $this->dir.'/project/vendor',
        );

        return (new \ReflectionMethod($steps, 'bridgeCore'))->invoke($steps);
    }
}

/** Settings in memory; the first read of the enabled list stands in for 2.1's migrate re-saving it. */
class MigrateDropsMissing implements SettingsRepositoryInterface
{
    /** @param \Closure():void|null $migrate what "migrate" does before it fails */
    public function __construct(private array $values, private ?string $afterMigrate = null, private ?\Closure $migrate = null)
    {
    }

    public function all(): array
    {
        return $this->values;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->values[$key] ?? $default;

        if ($key === 'extensions_enabled' && $this->afterMigrate !== null) {
            $this->values[$key] = $this->afterMigrate;
            $this->afterMigrate = null;
        }

        if ($key === 'extensions_enabled' && $this->migrate !== null) {
            ($this->migrate)();
            $this->migrate = null;
        }

        return $value;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function delete(string $keyLike): void
    {
        unset($this->values[$keyLike]);
    }
}
