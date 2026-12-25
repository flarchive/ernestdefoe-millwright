<?php

namespace ErnestDefoe\Millwright\Run;

use ErnestDefoe\Millwright\Apply\Tree;
use Flarum\Locale\TranslatorInterface;

/**
 * Stopping a run before any file has moved.
 *
 * The admin page drives steps back to back, so the run's lock is usually held
 * when Stop is pressed: the request is left in the run's folder and the next
 * step, by any driver, honours it before doing its item. Either way the run
 * ends failed ("stopped by …") with composer.json and composer.lock put back,
 * since working out what changes already rewrote them.
 */
class Stopping
{
    public const FILE = 'stop.requested';

    /** Written as the run leaves the phases a stop can end: see close(). */
    public const CLOSED = 'stop.closed';

    /** The phases in which nothing in vendor/ or the database has changed yet. */
    public const PHASES = ['plan', 'fetch'];

    public static function allowed(Run $run): bool
    {
        return ! $run->isFinished() && in_array($run->phase, self::PHASES, true);
    }

    /**
     * Leaves a Stop for the step holding the lock to honour. False once the run
     * is past the last point a stop can be honoured (see close()): too late.
     *
     * @throws \RuntimeException naming the file, when the request cannot be written
     */
    public static function request(string $runsDir, string $id, string $name, string $base): bool
    {
        return self::gated("$runsDir/$id", function (string $dir) use ($name, $base): bool {
            if (is_file($dir.'/'.self::CLOSED)) {
                return false;
            }

            if (@file_put_contents($dir.'/'.self::FILE, (string) json_encode(['name' => $name, 'base' => $base])) === false) {
                throw new \RuntimeException($dir.'/'.self::FILE);
            }

            return true;
        });
    }

    /**
     * The run is past the phases a stop can end: no Stop is accepted from now
     * on, and one accepted until now is handed back to be honoured, so a Stop
     * answered "stopping" is never dropped. Both under one gate, so a request
     * is either in before the close or refused after it.
     *
     * @return array{name:string, base:string}|null
     */
    public static function close(string $runsDir, string $id): ?array
    {
        return self::gated("$runsDir/$id", function (string $dir) use ($runsDir, $id): ?array {
            $stop = is_file($dir.'/'.self::CLOSED) ? null : self::pending($runsDir, $id);
            @unlink($dir.'/'.self::FILE);
            @touch($dir.'/'.self::CLOSED);

            return $stop;
        });
    }

    /**
     * @template T
     * @param \Closure(string):T $then
     * @return T
     */
    protected static function gated(string $dir, \Closure $then): mixed
    {
        $gate = @fopen($dir.'/stop.gate', 'c');

        if ($gate === false || ! flock($gate, LOCK_EX)) {
            // The run's folder cannot be written: neither can a request.
            return $then($dir);
        }

        try {
            return $then($dir);
        } finally {
            flock($gate, LOCK_UN);
            fclose($gate);
        }
    }

    /** @return array{name:string, base:string}|null */
    public static function pending(string $runsDir, string $id): ?array
    {
        $data = json_decode((string) @file_get_contents("$runsDir/$id/".self::FILE), true);

        return is_array($data) && is_string($data['name'] ?? null) && is_string($data['base'] ?? null) ? $data : null;
    }

    /** Stops it now: put the manifests back and record who stopped it, where. */
    public static function stop(TranslatorInterface $translator, RunStore $store, Run $run, string $name, string $base): Run
    {
        @unlink($store->dir()."/{$run->id}/".self::FILE);

        $left = [];

        foreach (['composer.json', 'composer.lock'] as $file) {
            $saved = $store->dir()."/{$run->id}/$file.before";

            // Written beside and renamed into place, keeping the file mode, as a rollback's put-back is.
            if (is_file($saved) && @file_get_contents($saved) !== @file_get_contents("$base/$file") && ! Tree::replaceFile($saved, "$base/$file")) {
                $left[] = $file;
            }
        }

        $where = $run->phase.($run->current() !== null ? ' → '.$run->current() : '');
        $stopped = $translator->trans('ernestdefoe-millwright.api.run.stopped_by', ['name' => $name]);
        $note = $translator->trans('ernestdefoe-millwright.api.run.failed_during', ['step' => $where, 'error' => $stopped]);

        // Said, not swallowed: a lock left describing the stopped update makes the next one plan nothing.
        if ($left !== []) {
            $note .= ' '.$translator->trans('ernestdefoe-millwright.api.run.stop_manifests_left', ['files' => implode(', ', $left), 'dir' => $store->dir().'/'.$run->id]);
        }

        $run = $run->failed($stopped, $where, time(), $note);
        $store->save($run);

        return $run;
    }
}
