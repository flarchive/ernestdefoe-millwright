<?php

/*
 * Runs while vendor/autoload.php loads, before any extension boots, on web
 * requests only. Four jobs, each a single cheap check when there is nothing to
 * do, and none loads a class unless there is:
 *
 *  - Honours Opcache::requestWebReset(). The service provider was too late:
 *    Flarum registers every extension's providers before booting any, so a
 *    stale compiled extend.php naming a class its new files deleted killed each
 *    request before the reset that would fix it could run (fbsfb.com,
 *    2026-10-15). One stat per request.
 *  - While an update's files are being swapped, keeps this request from
 *    booting half-swapped extensions (Run\Unfinished). One stat per request.
 *  - Redeems the one-time token a core update sends Flarum's own updater in
 *    place of the database credentials (see Host\UpdaterToken). One isset per
 *    request.
 *  - Puts the enabled list back after an undo of the hand-over to Flarum's
 *    Extension Manager, which left Millwright disabled (Run\HandOverUndone).
 *    One stat per request.
 *
 * Storage and config.php are looked for at Flarum's default places beside
 * vendor/; the service provider covers the reset for a site that moved its
 * storage.
 *
 * Inert while Millwright is disabled or idle: only Millwright writes the
 * reset flag, the swap marker or the hand-over note, or issues a token, so the
 * checks find nothing.
 */
if (PHP_SAPI !== 'cli') {
    // The newest loader is this site's: keyed by its vendor dir, symlinks intact.
    $earlyVendor = (string) array_key_first(Composer\Autoload\ClassLoader::getRegisteredLoaders());
    $earlyBase = dirname($earlyVendor);
    define('MILLWRIGHT_EARLY_STORAGE', $earlyBase.'/storage');

    if (is_file(MILLWRIGHT_EARLY_STORAGE.'/millwright-opcache-reset')) {
        ErnestDefoe\Millwright\Host\Opcache::honourWebReset(MILLWRIGHT_EARLY_STORAGE);
    }

    // In vendor/, so a forum whose storage/ lives elsewhere is guarded too.
    if (is_file($earlyVendor.'/.millwright-swapping.json')) {
        ErnestDefoe\Millwright\Run\Unfinished::honour($earlyVendor);
    }

    // Only after the hand-over to Flarum's Extension Manager was undone (Run\HandOverUndone).
    if (is_file(MILLWRIGHT_EARLY_STORAGE.'/millwright/hand-over.json')) {
        ErnestDefoe\Millwright\Run\HandOverUndone::honour($earlyBase, MILLWRIGHT_EARLY_STORAGE);
    }

    if (isset($_SERVER['HTTP_X_EXTENSION_MANAGER_TOKEN'])) {
        ErnestDefoe\Millwright\Host\UpdaterToken::honour($earlyBase, MILLWRIGHT_EARLY_STORAGE);
    }

    unset($earlyBase, $earlyVendor);
}
