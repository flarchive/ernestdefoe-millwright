<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Apply\Tree;
use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Run\HandOverUndone;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

/**
 * The Extension Manager's Undo of a hand-over put Millwright's files back but
 * left it disabled: the enabled list it re-saved without Millwright stayed
 * (2026-12-23). The early bootstrap writes the list from before the hand-over
 * back, before Flarum boots, and only for that undone run.
 */
class HandOverUndoneTest extends TestCase
{
    private string $base;

    private ConnectionInterface $db;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir().'/mw-undone-'.bin2hex(random_bytes(4));
        mkdir($this->base.'/storage/millwright/runs', 0775, true);

        // config.php the way Flarum writes it, prefix and all: nothing is booted when this runs.
        $database = ['driver' => 'sqlite', 'database' => $this->base.'/forum.sqlite', 'prefix' => 'mw_'];
        touch($database['database']);
        file_put_contents($this->base.'/config.php', '<?php return '.var_export(['database' => $database], true).';');

        $capsule = new Capsule();
        $capsule->addConnection($database);
        $this->db = $capsule->getConnection();
        $this->db->getSchemaBuilder()->create('settings', function ($table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
        $this->db->table('settings')->insert(['key' => 'extensions_enabled', 'value' => '["flarum-tags","flarum-extension-manager"]']);
    }

    protected function tearDown(): void
    {
        Tree::delete($this->base);
    }

    private function runRecorded(string $state): void
    {
        file_put_contents($this->base.'/storage/millwright/runs/r20261223-1.json', json_encode(['id' => 'r20261223-1', 'state' => $state]));
    }

    private function enabled(): string
    {
        return (string) $this->db->table('settings')->where('key', 'extensions_enabled')->value('value');
    }

    public function test_the_enabled_list_from_before_the_hand_over_is_written_back_once_it_is_undone(): void
    {
        $before = '["flarum-tags","flarum-extension-manager","ernestdefoe-millwright"]';
        HandOverUndone::remember($this->base.'/storage', 'r20261223-1', $before);
        $this->runRecorded('rolled-back');

        HandOverUndone::honour($this->base, $this->base.'/storage');

        $this->assertSame($before, $this->enabled());
        $this->assertTrue(StateFile::read($this->base.'/storage/millwright/'.HandOverUndone::NOTE)['enabledRestored']);
    }

    public function test_a_hand_over_that_stands_is_left_alone(): void
    {
        HandOverUndone::remember($this->base.'/storage', 'r20261223-1', '["ernestdefoe-millwright"]');
        $this->runRecorded('done');

        HandOverUndone::honour($this->base, $this->base.'/storage');

        $this->assertSame('["flarum-tags","flarum-extension-manager"]', $this->enabled());
    }

    /* Once written back, an admin who then disables Millwright on purpose keeps it disabled. */
    public function test_it_is_written_back_only_once(): void
    {
        HandOverUndone::remember($this->base.'/storage', 'r20261223-1', '["ernestdefoe-millwright"]');
        $this->runRecorded('rolled-back');
        HandOverUndone::honour($this->base, $this->base.'/storage');
        $this->db->table('settings')->where('key', 'extensions_enabled')->update(['value' => '["flarum-tags"]']);

        HandOverUndone::honour($this->base, $this->base.'/storage');

        $this->assertSame('["flarum-tags"]', $this->enabled());
    }

    public function test_the_early_bootstrap_looks_for_the_note_with_one_stat(): void
    {
        $bootstrap = (string) file_get_contents(dirname(__DIR__, 2).'/bootstrap/web-reset.php');

        $this->assertMatchesRegularExpression('/if \(is_file\(MILLWRIGHT_EARLY_STORAGE\.\'\/millwright\/hand-over\.json\'\)\) \{\s*ErnestDefoe\\\\Millwright\\\\Run\\\\HandOverUndone::honour/', $bootstrap);
        $this->assertSame('hand-over.json', HandOverUndone::NOTE);
    }
}
