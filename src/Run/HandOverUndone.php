<?php

namespace ErnestDefoe\Millwright\Run;

use ErnestDefoe\Millwright\Host\StateFile;
use ErnestDefoe\Millwright\Host\StorageDir;
use ErnestDefoe\Millwright\Work\Forum;
use ErnestDefoe\Millwright\Work\PendingUndo;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use Throwable;

/**
 * Finishing an undo of the hand-over, which Flarum's Extension Manager starts
 * and Millwright has to end.
 *
 * The Extension Manager's Undo puts Millwright's files back, but it re-saved the
 * enabled list without Millwright when it took over, and the database half of
 * an undo runs on the next request through the page that started it, which is
 * the Extension Manager's and is gone too. Left there, Millwright is installed
 * but disabled and the newer Flarum's migrations stay applied under the older
 * one (2.0.2 and Flarum 2.0's Extension Manager after Undo, 2026-12-23).
 *
 * So the hand-over leaves a note at a fixed place with the enabled list from
 * before it. Once an undo has put Millwright's files back:
 *
 *   - its early bootstrap (runs disabled or not) sees the note and the run
 *     recorded as rolled back, and writes the enabled list back before Flarum
 *     boots, so the same request already runs Millwright;
 *   - Millwright's service provider then finishes the database half and
 *     removes the note.
 *
 * The note only exists after a hand-over, and Millwright's files only exist
 * again after an undo of one, so every other request pays one stat.
 */
class HandOverUndone
{
    public const NOTE = 'hand-over.json';

    /** At the end of a hand-over that worked, with the enabled list from before it. */
    public static function remember(string $storagePath, string $runId, string $enabledBefore): void
    {
        StateFile::write(StorageDir::of($storagePath).'/'.self::NOTE, ['run' => $runId, 'enabled' => $enabledBefore, 'enabledRestored' => false]);
    }

    /**
     * Before Flarum boots: the enabled list back as it was, when the hand-over
     * has been undone. The database is reached from config.php directly, as
     * nothing is booted yet.
     */
    public static function honour(string $basePath, string $storagePath): void
    {
        $path = StorageDir::of($storagePath).'/'.self::NOTE;
        $note = StateFile::read($path);

        if (($note['enabledRestored'] ?? true) !== false || ! is_string($note['enabled'] ?? null) || self::state($storagePath, $note) !== Run::ROLLBACK) {
            return;
        }

        try {
            $config = include $basePath.'/config.php';

            if (! is_array($config) || ! is_array($config['database'] ?? null)) {
                return;
            }

            (new ConnectionFactory(new Container()))->make($config['database'])
                ->table('settings')->where('key', 'extensions_enabled')->update(['value' => $note['enabled']]);

            $note['enabledRestored'] = true;
            StateFile::write($path, $note);
        } catch (Throwable $e) {
            // Nothing is booted to log with yet, and a request must never fail for this: PHP's own log.
            error_log('[millwright] could not put the enabled extensions back after the hand-over was undone: '.$e->getMessage());
        }
    }

    /** After boot, with Millwright running again: the undo's database half, then the note goes. */
    public static function finish(TranslatorInterface $translator, Paths $paths, Forum $forum, RunStore $runs): void
    {
        $path = StorageDir::of($paths->storage).'/'.self::NOTE;

        if (! is_file($path)) {
            return;
        }

        $note = StateFile::read($path);
        $run = is_string($note['run'] ?? null) ? $runs->load($note['run']) : null;

        // Never undone: the hand-over stands, and this copy of Millwright is not the one in use.
        if ($run === null || $run->state !== Run::ROLLBACK || ($note['enabledRestored'] ?? false) !== true) {
            return;
        }

        $error = PendingUndo::finish($translator, $run, $paths, $forum);

        if ($error === null) {
            @unlink($path);
        } else {
            $forum->log->error('[millwright] the database half of the hand-over\'s undo did not finish: '.$error);
        }
    }

    /** @param array<string,mixed> $note */
    protected static function state(string $storagePath, array $note): ?string
    {
        $run = $note['run'] ?? null;

        if (! is_string($run) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $run)) {
            return null;
        }

        $record = StateFile::read(StorageDir::of($storagePath).'/runs/'.$run.'.json');

        return is_string($record['state'] ?? null) ? $record['state'] : null;
    }
}
