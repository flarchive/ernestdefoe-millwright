<?php

namespace ErnestDefoe\Millwright\Tests\Unit;

use ErnestDefoe\Millwright\Plan\CoreSubclasses;
use PHPUnit\Framework\TestCase;

/**
 * irmmr/flarum-ext-rtl replaces Flarum's LESS compiler with a subclass that calls readCache(); Flarum 2.1
 * removed it and every stylesheet failed to build, while the compatibility check said it was fine (dev,
 * 2026-12-06). These are its shapes: a compiler that inherits through a core trait, an extension that passes
 * a method as a first-class callable.
 */
class CoreSubclassesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-subclass-'.bin2hex(random_bytes(6));

        foreach (['old', 'new'] as $v) {
            $compiler = $v === 'old'
                ? "public function readCache() {}\n    public function writeCache() {}\n    public function compile() {}"
                : 'public function compile() {}';
            $this->write("$v/Frontend/Compiler/Concerns/HasSources.php", "<?php\nnamespace Flarum\\Frontend\\Compiler\\Concerns;\ntrait HasSources\n{\n    public function addSources() {}\n}\n");
            $this->write("$v/Frontend/Compiler/RevisionCompiler.php", "<?php\nnamespace Flarum\\Frontend\\Compiler;\nuse Flarum\\Frontend\\Compiler\\Concerns\\HasSources;\nclass RevisionCompiler\n{\n    use HasSources;\n\n    public function getUrl() {}\n}\n");
            $this->write("$v/Frontend/Compiler/LessCompiler.php", "<?php\nnamespace Flarum\\Frontend\\Compiler;\nclass LessCompiler extends RevisionCompiler\n{\n    $compiler\n}\n");
            $this->write("$v/Queue/AbstractJob.php", "<?php\nnamespace Flarum\\Queue;\nclass AbstractJob\n{\n}\n");
        }

        $this->write('ext/rtl/composer.json', json_encode(['name' => 'acme/rtl', 'type' => 'flarum-extension', 'autoload' => ['psr-4' => ['Acme\\Rtl\\' => 'src/']]]));
        $this->write('ext/rtl/src/RtlLessCompiler.php', "<?php\nnamespace Acme\\Rtl;\nuse Flarum\\Frontend\\Compiler\\LessCompiler;\nclass RtlLessCompiler extends LessCompiler\n{\n    public function compile()\n    {\n        \$this->addSources();\n        return ['get' => \$this->readCache(...), 'set' => [\$this, 'writeCache'], 'own' => \$this->rtl()];\n    }\n\n    protected function rtl() {}\n}\n");
        $this->write('ext/job/composer.json', json_encode(['name' => 'acme/job', 'type' => 'flarum-extension', 'autoload' => ['psr-4' => ['Acme\\Job\\' => 'src/']]]));
        $this->write('ext/job/src/SendJob.php', "<?php\nnamespace Acme\\Job;\nuse Flarum\\Queue\\AbstractJob;\nclass SendJob extends AbstractJob\n{\n    public function handle() { \$this->gone(); }\n}\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_the_panel_names_an_extension_that_subclasses_part_of_flarum(): void
    {
        $lock = [['name' => 'acme/rtl', 'type' => 'flarum-extension'], ['name' => 'acme/job', 'type' => 'flarum-extension'], ['name' => 'flarum/tags', 'type' => 'flarum-extension']];
        @mkdir($this->dir.'/vendor/acme', 0775, true);
        symlink($this->dir.'/ext/rtl', $this->dir.'/vendor/acme/rtl');
        symlink($this->dir.'/ext/job', $this->dir.'/vendor/acme/job');

        $this->assertSame(
            [['package' => 'acme/rtl', 'classes' => ['Flarum\\Frontend\\Compiler\\LessCompiler']]],
            CoreSubclasses::find($lock, $this->dir.'/vendor', $this->dir.'/old'),
            'AbstractJob is meant to be extended and is not named'
        );
    }

    public function test_it_is_broken_only_on_the_flarum_that_removed_what_it_calls(): void
    {
        $dirs = ['acme/rtl' => $this->dir.'/ext/rtl', 'acme/job' => $this->dir.'/ext/job'];

        $this->assertSame([], CoreSubclasses::broken($dirs, $this->dir.'/old'));
        $this->assertSame(
            [['package' => 'acme/rtl', 'class' => 'RtlLessCompiler', 'parent' => 'Flarum\\Frontend\\Compiler\\LessCompiler', 'missing' => ['readCache', 'writeCache']]],
            CoreSubclasses::broken($dirs, $this->dir.'/new')
        );
    }

    /** What it cannot follow, it does not guess at: a parent with __call answers anything. */
    public function test_it_never_blocks_on_a_doubt(): void
    {
        file_put_contents($this->dir.'/new/Frontend/Compiler/LessCompiler.php', "<?php\nnamespace Flarum\\Frontend\\Compiler;\nclass LessCompiler extends RevisionCompiler\n{\n    public function __call(\$m, \$a) {}\n}\n");

        $this->assertSame([], CoreSubclasses::broken(['acme/rtl' => $this->dir.'/ext/rtl'], $this->dir.'/new'));
    }

    private function write(string $path, string $content): void
    {
        @mkdir(dirname($this->dir.'/'.$path), 0775, true);
        file_put_contents($this->dir.'/'.$path, $content);
    }
}
