<?php

/*
 * Millwright's early bootstrap while an update replaces Millwright itself.
 *
 * Copied to vendor/.millwright-early.php, and Composer's files entry pointed at
 * the copy, for the length of such a swap: between its two renames the package
 * is absent, and an entry inside it would fail every request before recovery
 * could run. Loads the package where it is, else a whole copy of it from the run
 * (the staged new version, or the old one in the trash), else answers "being
 * updated". The rebuild after the swap points the entry back at the package.
 * Only this run's copies count: the staged one and the exact trash name of the
 * version it replaces, never another copy kept in the trash.
 */
(static function (): void {
    $prefix = 'ErnestDefoe\\Millwright\\';
    // Written in by Swapper::protectOwnBootstrap().
    $trashName = null;
    $vendor = __DIR__.'/ernestdefoe/millwright';
    $candidates = [$vendor];
    $marker = json_decode((string) @file_get_contents(__DIR__.'/.millwright-swapping.json'), true);

    if (is_array($marker) && is_string($marker['storage'] ?? null) && is_string($marker['run'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $marker['run'])) {
        $own = $marker['storage'].'/millwright';
        $staged = [$own.'/runs/'.$marker['run'].'/staging/ernestdefoe/millwright'];
        $trash = is_string($trashName) && $trashName !== '' && ! str_contains($trashName, '/') ? [$own.'/trash/'.$trashName] : [];

        /*
         * While the marker is up, the copy in vendor/ may be half deleted (a move
         * across filesystems deletes its source file by file), so the copy this
         * swap is heading for comes first: the staged one going forwards, the old
         * one in the trash going back.
         */
        $candidates = ($marker['direction'] ?? '') === 'back'
            ? [...$trash, $vendor, ...$staged]
            : [...$staged, $vendor, ...$trash];

        // A copy whose move is still deleting its source is the whole one (Tree::copyMove()).
        usort($candidates, static fn (string $a, string $b): int => (int) is_file($b.'/.millwright-copied') <=> (int) is_file($a.'/.millwright-copied'));
    }

    foreach ($candidates as $dir) {
        if (! is_file($dir.'/bootstrap/web-reset.php') || ! is_dir($dir.'/src')) {
            continue;
        }

        if ($dir !== $vendor) {
            // Ahead of Composer's map, which points at the absent package.
            spl_autoload_register(static function (string $class) use ($dir, $prefix): void {
                if (str_starts_with($class, $prefix) && is_file($file = $dir.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php')) {
                    require $file;
                }
            }, true, true);
        }

        require $dir.'/bootstrap/web-reset.php';

        return;
    }

    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
        header('Retry-After: 5');
        header('X-Millwright: updating');
        echo 'This forum is being updated. It will be back in a few seconds.';
        exit;
    }
})();
