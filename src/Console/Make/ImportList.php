<?php

namespace Brume\Console\Make;

/**
 * The `use` lines of a generated file. Fixed classes keep their short names; every other class gets its
 * short name, or `<Name>Model` (then a number) when that name is already taken.
 */
class ImportList
{
    /** @var array<string, string> lower-cased short name => class */
    private array $taken = [];

    /** @var array<string, string> class => alias */
    private array $aliases = [];

    /**
     * @param  list<class-string>  $fixed
     */
    public function __construct(string $ownClass, array $fixed)
    {
        $this->taken[strtolower($ownClass)] = '';
        foreach ($fixed as $class) {
            $this->taken[strtolower(class_basename($class))] = $class;
            $this->aliases[$class] = class_basename($class);
        }
    }

    public function add(string $class): string
    {
        $class = ltrim($class, '\\');
        if (isset($this->aliases[$class])) {
            return $this->aliases[$class];
        }

        $base = class_basename($class);
        $alias = $base;
        for ($n = 1; isset($this->taken[strtolower($alias)]); $n++) {
            $alias = $base.'Model'.($n > 1 ? $n : '');
        }
        $this->taken[strtolower($alias)] = $class;

        return $this->aliases[$class] = $alias;
    }

    /**
     * @param  list<string>  $skip  fixed classes the file does not use
     */
    public function statements(array $skip = []): string
    {
        $lines = [];
        foreach ($this->aliases as $class => $alias) {
            if (in_array($class, $skip, true)) {
                continue;
            }
            $lines[] = 'use '.$class.($alias !== class_basename($class) ? ' as '.$alias : '').';';
        }
        sort($lines);

        return implode("\n", $lines);
    }
}
