<?php

namespace ErnestDefoe\Millwright\Work;

use ErnestDefoe\Millwright\Plan\LockDiff;
use ErnestDefoe\Millwright\Plan\SourceArchive;
use ErnestDefoe\Millwright\Run\StoppedBeforeChange;

/**
 * An address for each package that has no archive in the lock, worked out
 * from its git source and asked before anything moves; see SourceArchive.
 *
 * A package none of them answers for, or one from a path repository, stops
 * the plan here, named, with the way out, and with the manifests put back:
 * nothing has been downloaded or moved, so there is nothing to undo. Without this, such
 * a package was planned, never fetched, and failed in apply with "Nothing
 * staged", putting the whole run back.
 */
class SourceOnly
{
    public function __construct(
        protected RunContext $run,
        protected Fetcher $fetcher,
        /** @var \Closure(): void puts composer.json and the lock back as they were */
        protected \Closure $putBack,
    ) {
    }

    /**
     * @param array<string,array<string,mixed>> $packages see LockDiff::withoutArchive()
     * @return array<string,array{url:string,type:string,reference:?string,shasum:null,from:string}>
     */
    public function archives(array $packages): array
    {
        $out = [];
        $none = [];
        $paths = [];

        foreach ($packages as $name => $package) {
            $source = (array) ($package['source'] ?? []);
            $url = LockDiff::isPath($package) ? null : $this->fetcher->archiveFor($source);

            if ($url !== null) {
                $out[$name] = ['url' => $url, 'type' => 'zip', 'reference' => SourceArchive::commit($source), 'shasum' => null, 'from' => 'source'];
            } elseif (LockDiff::isPath($package)) {
                $paths[] = $name;
            } else {
                $none[] = $name;
            }
        }

        if ($none === [] && $paths === []) {
            return $out;
        }

        $t = $this->run->translator;
        $refused = [...$none, ...$paths];
        $command = $this->run->mode === 'install' && $this->run->requested !== []
            ? 'composer require '.implode(' ', $this->run->requested)
            : 'composer update '.implode(' ', $refused);

        $why = array_filter([
            $none === [] ? null : $t->trans('ernestdefoe-millwright.api.composer.no_archive_at_source', ['packages' => implode(', ', $none), 'count' => count($none)]),
            $paths === [] ? null : $t->trans('ernestdefoe-millwright.api.composer.no_archive_path', ['packages' => implode(', ', $paths), 'count' => count($paths)]),
        ]);

        ($this->putBack)();

        throw new StoppedBeforeChange(implode(' ', $why).' '.$t->trans('ernestdefoe-millwright.api.composer.no_archive_way_out', ['command' => $command]));
    }
}
