<?php

namespace ErnestDefoe\Millwright\Plan;

/**
 * Extensions that subclass a part of Flarum that is not meant to be extended,
 * and whether the new Flarum still has what they call on it.
 *
 * irmmr/flarum-ext-rtl replaces Flarum's LESS compiler with a subclass of it
 * and calls its readCache(). Flarum 2.1 removed that method, so every
 * stylesheet failed to build and every page that needed one answered 500. Its
 * composer.json allows `^2.0`, and it ships no class under Flarum's own name,
 * so neither the compatibility check nor CoreOverrides saw it (dev, 2026-12-06).
 *
 * find() names such extensions for the Flarum panel before anything is
 * pressed. broken() reads the NEW Flarum, already downloaded to the run's
 * staging area, and names every method one of them calls on its Flarum parent
 * that the new version no longer has: the update stops on that before any file
 * moves. Anything it cannot follow (a parent outside flarum/core, a trait) is
 * left alone rather than guessed at, so it never blocks on a doubt.
 */
class CoreSubclasses
{
    /** Classes meant to be extended though not declared abstract, and namespaces of events and extenders. */
    protected const MEANT_TO_BE_EXTENDED = ['Flarum\\Queue\\AbstractJob'];

    /**
     * @param list<array<string,mixed>> $lockPackages
     * @return list<array{package:string, classes:list<string>}> package => the Flarum classes it subclasses
     */
    public static function find(array $lockPackages, string $vendorDir, string $coreSrc): array
    {
        $found = [];

        foreach (self::extensions($lockPackages) as $name) {
            $parents = array_values(array_unique(array_column(self::subclassesIn(rtrim($vendorDir, '/').'/'.$name, $coreSrc), 'parent')));

            if ($parents !== []) {
                $found[] = ['package' => $name, 'classes' => $parents];
            }
        }

        return $found;
    }

    /**
     * @param array<string,string> $packageDirs package => the directory of the version that will be installed
     * @return list<array{package:string, class:string, parent:string, missing:list<string>}>
     */
    public static function broken(array $packageDirs, string $targetCoreSrc): array
    {
        $broken = [];

        foreach ($packageDirs as $package => $dir) {
            foreach (self::subclassesIn($dir, $targetCoreSrc) as $sub) {
                $available = self::methodsOf($sub['parent'], $targetCoreSrc);

                // Unknown, or a parent that answers any call (__call): nothing can be said to be missing.
                if ($available === null || in_array('__call', $available, true)) {
                    continue;
                }

                $missing = array_values(array_diff($sub['calls'], $sub['own'], $available));

                if ($missing !== []) {
                    $broken[] = ['package' => $package, 'class' => $sub['class'], 'parent' => $sub['parent'], 'missing' => $missing];
                }
            }
        }

        return $broken;
    }

    /**
     * @param list<array<string,mixed>> $lockPackages
     * @return list<string>
     */
    public static function extensions(array $lockPackages): array
    {
        $names = [];

        foreach ($lockPackages as $package) {
            $name = (string) ($package['name'] ?? '');

            if ($name !== '' && ! str_starts_with($name, 'flarum/') && ($package['type'] ?? '') === 'flarum-extension') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Every class in a package that extends a concrete flarum/core class.
     *
     * @return list<array{class:string, parent:string, calls:list<string>, own:list<string>}>
     */
    public static function subclassesIn(string $packageDir, string $coreSrc): array
    {
        $composer = json_decode((string) @file_get_contents($packageDir.'/composer.json'), true);
        $out = [];

        foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $dirs) {
            foreach ((array) $dirs as $dir) {
                $base = rtrim($packageDir.'/'.trim((string) $dir, '/'), '/');

                if (! is_dir($base) || str_contains((string) $dir, '..')) {
                    continue;
                }

                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
                    if ($file->getExtension() === 'php' && ($sub = self::subclassIn((string) file_get_contents($file->getPathname()), $coreSrc)) !== null) {
                        $out[] = $sub;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{class:string, parent:string, calls:list<string>, own:list<string>}|null */
    protected static function subclassIn(string $source, string $coreSrc): ?array
    {
        if (! preg_match('/\bclass\s+(\w+)\s+extends\s+(\\\\?[\w\\\\]+)/', $source, $m)) {
            return null;
        }

        $parent = self::resolve($m[2], $source);

        if ($parent === null || ! self::isConcreteCore($parent, $coreSrc)) {
            return null;
        }

        preg_match_all('/(?:\$this->|parent::|static::|self::)(\w+)\s*\(|\[\s*\$this\s*,\s*[\'"](\w+)[\'"]\s*\]/', $source, $found);
        $calls = [1 => array_values(array_filter(array_merge($found[1], $found[2])))];
        preg_match_all('/function\s+&?\s*(\w+)\s*\(/', $source, $own);

        return [
            'class' => $m[1],
            'parent' => $parent,
            'calls' => array_values(array_unique($calls[1])),
            // A class that pulls in a trait has methods this cannot see: nothing it calls counts as missing.
            'own' => self::traitsOf($source) === [] ? $own[1] : $calls[1],
        ];
    }

    protected static function resolve(string $name, string $source): ?string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $first = explode('\\', $name)[0];

        if (preg_match('/^use\s+([\w\\\\]+?\\\\'.preg_quote($first, '/').')\s*;/m', $source, $u)
            || preg_match('/^use\s+([\w\\\\]+)\s+as\s+'.preg_quote($first, '/').'\s*;/m', $source, $u)) {
            return $u[1].substr($name, strlen($first));
        }

        return preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $source, $ns) ? $ns[1].'\\'.$name : null;
    }

    protected static function isConcreteCore(string $class, string $coreSrc): bool
    {
        if (! str_starts_with($class, 'Flarum\\') || in_array($class, self::MEANT_TO_BE_EXTENDED, true)
            || str_starts_with($class, 'Flarum\\Extend\\') || str_contains($class, '\\Event\\')) {
            return false;
        }

        $source = @file_get_contents(self::fileOf($class, $coreSrc));

        return is_string($source) && ! preg_match('/\babstract\s+class\b/', $source);
    }

    /**
     * Every method a flarum/core class has, its own parents' included; null when
     * the chain leaves flarum/core or uses a trait, where this cannot see it all.
     *
     * @return list<string>|null
     */
    public static function methodsOf(string $class, string $coreSrc, int $depth = 0): ?array
    {
        $source = @file_get_contents(self::fileOf($class, $coreSrc));

        if (! is_string($source) || $depth > 10) {
            return null;
        }

        preg_match_all('/function\s+&?\s*(\w+)\s*\(/', $source, $m);
        $methods = $m[1];

        // Traits the class uses: Flarum's own are read too; any other means this cannot see every method.
        foreach (self::traitsOf($source) as $trait) {
            $traitMethods = str_starts_with($trait, 'Flarum\\') ? self::methodsOf($trait, $coreSrc, $depth + 1) : null;

            if ($traitMethods === null) {
                return null;
            }

            $methods = array_merge($methods, $traitMethods);
        }

        if (! preg_match('/\b(?:class|trait)\s+\w+\s+extends\s+(\\\\?[\w\\\\]+)/', $source, $p)) {
            return array_values(array_unique($methods));
        }

        $parent = self::resolve($p[1], $source);
        $inherited = $parent !== null && str_starts_with($parent, 'Flarum\\') ? self::methodsOf($parent, $coreSrc, $depth + 1) : null;

        return $inherited === null ? null : array_values(array_unique(array_merge($methods, $inherited)));
    }

    /**
     * The traits a class body uses, resolved to full names.
     *
     * @return list<string>
     */
    protected static function traitsOf(string $source): array
    {
        $body = substr($source, (int) strpos($source, '{', (int) strpos($source, 'class ') ?: (int) strpos($source, 'trait ')));

        if (! preg_match_all('/^\s{4}use\s+([\w\\\\,\s]+);/m', $body, $m)) {
            return [];
        }

        $traits = [];

        foreach ($m[1] as $list) {
            foreach (array_map('trim', explode(',', $list)) as $name) {
                $traits[] = self::resolve($name, $source) ?? $name;
            }
        }

        return $traits;
    }

    protected static function fileOf(string $class, string $coreSrc): string
    {
        return rtrim($coreSrc, '/').'/'.str_replace('\\', '/', substr($class, strlen('Flarum\\'))).'.php';
    }
}
