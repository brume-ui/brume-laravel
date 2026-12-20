<?php

namespace Brume\Console\Make;

use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;

/** Collect all destinations before touching the project. */
final class FilePlan
{
    private array $files = [];

    public function __construct(private string $root, private Filesystem $fs) {}

    public function check(string $path): void
    {
        if (! str_starts_with($path, $this->root.DIRECTORY_SEPARATOR) || is_link($this->root)) {
            throw new InvalidArgumentException("Outside the application: {$path}");
        }
        $part = $this->root;
        $relative = substr($path, strlen($part) + 1);
        foreach (explode(DIRECTORY_SEPARATOR, $relative) as $segment) {
            $part .= DIRECTORY_SEPARATOR.$segment;
            if (in_array($segment, ['', '.', '..'], true) || str_contains($segment, '\\') || is_link($part)
                || (file_exists($part) && ($part === $path ? ! is_file($part) : ! is_dir($part)))) {
                throw new InvalidArgumentException("Unsafe scaffold path: {$path}");
            }
        }
    }

    public function add(string $path, string $source, bool $replace = false): void
    {
        $this->check($path);
        if (isset($this->files[$path])) {
            throw new InvalidArgumentException("Duplicate destination: {$path}");
        }
        token_get_all($source, TOKEN_PARSE);
        $old = is_file($path) ? $this->fs->get($path) : null;
        $this->files[$path] = [$source, $old, $replace];
    }

    public function apply(bool $preview, bool $diff, callable $output): void
    {
        $conflicts = [];
        foreach ($this->files as $path => [$source, $old, $replace]) {
            $relative = substr($path, strlen($this->root) + 1);
            if ($old === $source) {
                $output("Unchanged {$relative}");

                continue;
            }
            if ($old !== null && ! $replace) {
                $conflicts[] = $relative;
            }
            if ($preview || $diff) {
                $status = $old === null ? 'Create' : ($replace ? 'Update' : 'Conflict');
                $output("{$status} {$relative}");
                if ($diff) {
                    $output($this->diff($relative, $old, $source));
                } else {
                    $output($source);
                }
            }
        }
        if ($preview || $diff) {
            return;
        }
        if ($conflicts !== []) {
            throw new InvalidArgumentException(__('brume::make.exists', ['path' => implode(', ', $conflicts)]));
        }
        foreach ($this->files as $path => [$source, $old]) {
            if ($old === $source) {
                continue;
            }
            $this->check($path);
            $this->fs->ensureDirectoryExists(dirname($path));
            $this->check($path);
            if ($old === null) {
                $file = @fopen($path, 'xb');
                if (! $file) {
                    throw new InvalidArgumentException("Cannot create {$path}");
                }
                try {
                    if (fwrite($file, $source) !== strlen($source)) {
                        throw new InvalidArgumentException("Incomplete write to {$path}");
                    }
                } finally {
                    fclose($file);
                }
            } else {
                if ($this->fs->get($path) !== $old) {
                    throw new InvalidArgumentException("File changed during generation: {$path}");
                }
                $this->fs->replace($path, $source, fileperms($path) & 0777);
            }
            $output(__('brume::make.created', ['path' => substr($path, strlen($this->root) + 1)]));
        }
    }

    /** Show the changed span with common leading and trailing lines elided. */
    private function diff(string $path, ?string $old, string $source): string
    {
        $before = $old === null ? [] : explode("\n", $old);
        $after = explode("\n", $source);
        $start = 0;
        while (isset($before[$start], $after[$start]) && $before[$start] === $after[$start]) {
            $start++;
        }
        $a = count($before);
        $b = count($after);
        while ($a > $start && $b > $start && $before[$a - 1] === $after[$b - 1]) {
            $a--;
            $b--;
        }
        $lines = ['--- '.($old === null ? '/dev/null' : "a/{$path}"), "+++ b/{$path}", '@@ -'.($start + 1).','.($a - $start).' +'.($start + 1).','.($b - $start).' @@'];
        foreach (array_slice($before, $start, $a - $start) as $line) {
            $lines[] = '-'.$line;
        }
        foreach (array_slice($after, $start, $b - $start) as $line) {
            $lines[] = '+'.$line;
        }

        return implode("\n", $lines);
    }
}
