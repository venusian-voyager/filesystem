<?php

namespace Voyager\Filesystem;

use ErrorException;
use FilesystemIterator;
use Voyager\NutsAndBolts\LazyCollection;
use Voyager\Filesystem\Offloading\Offloader;
use Voyager\Filesystem\Offloading\PathLanes;
use Voyager\NutsAndBolts\Concerns\Conditionable;
use Voyager\NutsAndBolts\Concerns\Macroable;
use RuntimeException;
use SplFileObject;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Mime\MimeTypes;
use Voyager\Contracts\Filesystem\FileNotFoundException;
use Symfony\Component\Filesystem\Filesystem as SymfonyFilesystem;

class Filesystem
{
    use Conditionable, Macroable;

    /** Orders the offloaded calls by path; made the first time via() is called. */
    private ?PathLanes $lanes = null;

    /**
     * Determine if a file or directory exists.
     *
     * @param  string  $path
     */
    public function exists(string $path): bool
    {
        $this->settle($path);

        return file_exists($path);
    }

    /**
     * Determine if a file or directory is missing.
     *
     * @param  string  $path
     */
    public function missing(string $path): bool
    {
        return ! $this->exists($path);
    }

    /**
     * Get the contents of a file.
     *
     * @param  string  $path
     * @param  bool  $lock
     *
     * @throws \Voyager\Contracts\Filesystem\FileNotFoundException
     */
    public function get(string $path, bool $lock = false): string
    {
        $this->settle($path);

        if ($this->isFile($path)) {
            return $lock ? $this->sharedGet($path) : file_get_contents($path);
        }

        throw new FileNotFoundException("File does not exist at path {$path}.");
    }

    /**
     * Get the contents of a file as decoded JSON.
     *
     * @param  string  $path
     * @param  int  $flags
     * @param  bool  $lock
     * @return array|null
     *
     * @throws \Voyager\Contracts\Filesystem\FileNotFoundException
     */
    public function json(string $path, int $flags = 0, bool $lock = false): ?array
    {
        return json_decode($this->get($path, $lock), true, 512, $flags);
    }

    /**
     * Get contents of a file with shared access.
     *
     * @param  string  $path
     */
    public function sharedGet(string $path): string
    {
        $this->settle($path);

        $contents = '';

        $handle = fopen($path, 'rb');

        if ($handle) {
            try {
                if (flock($handle, LOCK_SH)) {
                    clearstatcache(true, $path);

                    $contents = stream_get_contents($handle);

                    flock($handle, LOCK_UN);
                }
            } finally {
                fclose($handle);
            }
        }

        return $contents;
    }

    /**
     * Get the returned value of a file.
     *
     * @param  string  $path
     * @param  array  $data
     *
     * @throws \Voyager\Contracts\Filesystem\FileNotFoundException
     */
    public function getRequire(string $path, array $data = []): mixed
    {
        $this->settle($path);

        if ($this->isFile($path)) {
            $__path = $path;
            $__data = $data;

            return (static function () use ($__path, $__data) {
                extract($__data, EXTR_SKIP);

                return require $__path;
            })();
        }

        throw new FileNotFoundException("File does not exist at path {$path}.");
    }

    /**
     * Require the given file once.
     *
     * @param  string  $path
     * @param  array  $data
     *
     * @throws \Voyager\Contracts\Filesystem\FileNotFoundException
     */
    public function requireOnce(string $path, array $data = []): mixed
    {
        $this->settle($path);

        if ($this->isFile($path)) {
            $__path = $path;
            $__data = $data;

            return (static function () use ($__path, $__data) {
                extract($__data, EXTR_SKIP);

                return require_once $__path;
            })();
        }

        throw new FileNotFoundException("File does not exist at path {$path}.");
    }

    /**
     * Get the contents of a file one line at a time.
     *
     * @param  string  $path
     * @return \Voyager\NutsAndBolts\LazyCollection
     *
     * @throws \Voyager\Contracts\Filesystem\FileNotFoundException
     */
    public function lines(string $path): LazyCollection
    {
        $this->settle($path);

        if (! $this->isFile($path)) {
            throw new FileNotFoundException(
                "File does not exist at path {$path}."
            );
        }

        return new LazyCollection(function () use ($path) {
            $file = new SplFileObject($path);

            $file->setFlags(SplFileObject::DROP_NEW_LINE);

            while (! $file->eof()) {
                yield $file->fgets();
            }
        });
    }

    /**
     * Get the hash of the file at the given path.
     *
     * @param  string  $path
     * @param  string  $algorithm
     */
    public function hash(string $path, string $algorithm = 'md5'): false|string
    {
        $this->settle($path);

        return hash_file($algorithm, $path);
    }

    /**
     * Write the contents of a file.
     *
     * @param  string  $path
     * @param  string  $contents
     * @param  bool  $lock
     */
    public function put(string $path, string $contents, bool $lock = false): bool|int
    {
        $this->settle($path);

        return file_put_contents($path, $contents, $lock ? LOCK_EX : 0);
    }

    /**
     * Write the contents of a file, replacing it atomically if it already exists.
     *
     * @param  string  $path
     * @param  string  $content
     * @param  int|null  $mode
     */
    public function replace(string $path, string $content, ?int $mode = null): void
    {
        $this->settle($path);

        // If the path already exists and is a symlink, get the real path...
        clearstatcache(true, $path);

        $path = realpath($path) ?: $path;

        $tempPath = tempnam(dirname($path), basename($path));

        // Fix permissions of tempPath because `tempnam()` creates it with permissions set to 0600...
        if (! is_null($mode)) {
            @chmod($tempPath, $mode);
        } else {
            @chmod($tempPath, 0777 - umask());
        }

        file_put_contents($tempPath, $content);

        rename($tempPath, $path);
    }

    /**
     * Replace a given string within a given file.
     *
     * @param  array|string  $search
     * @param  array|string  $replace
     * @param  string  $path
     */
    public function replaceInFile(array|string $search, array|string $replace, string $path): void
    {
        $this->settle($path);

        file_put_contents($path, str_replace($search, $replace, file_get_contents($path)));
    }

    /**
     * Prepend to a file.
     *
     * @param  string  $path
     * @param  string  $data
     */
    public function prepend(string $path, string $data): bool|int
    {
        $this->settle($path);

        if ($this->exists($path)) {
            return $this->put($path, $data.$this->get($path));
        }

        return $this->put($path, $data);
    }

    /**
     * Append to a file.
     *
     * @param  string  $path
     * @param  string  $data
     * @param  bool  $lock
     */
    public function append(string $path, string $data, bool $lock = false): int|false
    {
        $this->settle($path);

        return file_put_contents($path, $data, FILE_APPEND | ($lock ? LOCK_EX : 0));
    }

    /**
     * Get or set UNIX mode of a file or directory.
     *
     * @param  string  $path
     * @param  int|null  $mode
     */
    public function chmod(string $path, ?int $mode = null): string|bool
    {
        $this->settle($path);

        if ($mode) {
            return chmod($path, $mode);
        }

        return substr(sprintf('%o', fileperms($path)), -4);
    }

    /**
     * Delete the file at a given path.
     *
     * @param  string|array  $paths
     */
    public function delete(array|string $paths): bool
    {
        $this->settle(...array_values((array) $paths));

        $paths = is_array($paths) ? $paths : func_get_args();

        $success = true;

        foreach ($paths as $path) {
            try {
                if (@unlink($path)) {
                    clearstatcache(false, $path);
                } else {
                    $success = false;
                }
            } catch (ErrorException) {
                $success = false;
            }
        }

        return $success;
    }

    /**
     * Move a file to a new location.
     *
     * @param  string  $path
     * @param  string  $target
     */
    public function move(string $path, string $target): bool
    {
        $this->settle($path, $target);

        return rename($path, $target);
    }

    /**
     * Copy a file to a new location.
     *
     * @param  string  $path
     * @param  string  $target
     */
    public function copy(string $path, string $target): bool
    {
        $this->settle($path, $target);

        return copy($path, $target);
    }

    /**
     * Create a symlink to the target file or directory. On Windows, a hard link is created if the target is a file.
     *
     * @param  string  $target
     * @param  string  $link
     */
    public function link(string $target, string $link): ?bool
    {
        $this->settle($link);

        if (! windows_os()) {
            if (function_exists('symlink')) {
                return symlink($target, $link);
            } else {
                return exec('ln -s '.escapeshellarg($target).' '.escapeshellarg($link)) !== false;
            }
        }

        $mode = $this->isDirectory($target) ? 'J' : 'H';

        exec("mklink /{$mode} ".escapeshellarg($link).' '.escapeshellarg($target));

        return null;
    }

    /**
     * Create a relative symlink to the target file or directory.
     *
     * @param  string  $target
     * @param  string  $link
     *
     * @throws \RuntimeException
     */
    public function relativeLink(string $target, string $link): void
    {
        $this->settle($link);

        if (! class_exists(SymfonyFilesystem::class)) {
            throw new RuntimeException(
                'To enable support for relative links, please install the symfony/filesystem package.'
            );
        }

        $relativeTarget = (new SymfonyFilesystem)->makePathRelative($target, dirname($link));

        $this->link($this->isFile($target) ? rtrim($relativeTarget, '/') : $relativeTarget, $link);
    }

    /**
     * Extract the file name from a file path.
     *
     * @param  string  $path
     */
    public function name(string $path): string
    {
        return pathinfo($path, PATHINFO_FILENAME);
    }

    /**
     * Extract the trailing name component from a file path.
     *
     * @param  string  $path
     */
    public function basename(string $path): string
    {
        return pathinfo($path, PATHINFO_BASENAME);
    }

    /**
     * Extract the parent directory from a file path.
     *
     * @param  string  $path
     */
    public function dirname(string $path): string
    {
        return pathinfo($path, PATHINFO_DIRNAME);
    }

    /**
     * Extract the file extension from a file path.
     *
     * @param  string  $path
     */
    public function extension(string $path): string
    {
        return pathinfo($path, PATHINFO_EXTENSION);
    }

    /**
     * Guess the file extension from the MIME type of a given file.
     *
     * @param  string  $path
     *
     * @throws \RuntimeException
     */
    public function guessExtension(string $path): ?string
    {
        if (! class_exists(MimeTypes::class)) {
            throw new RuntimeException(
                'To enable support for guessing extensions, please install the symfony/mime package.'
            );
        }

        return (new MimeTypes)->getExtensions($this->mimeType($path))[0] ?? null;
    }

    /**
     * Get the file type of a given file.
     *
     * @param  string  $path
     */
    public function type(string $path): false|string
    {
        $this->settle($path);

        return filetype($path);
    }

    /**
     * Get the MIME type of a given file.
     *
     * @param  string  $path
     */
    public function mimeType(string $path): false|string
    {
        $this->settle($path);

        return finfo_file(finfo_open(FILEINFO_MIME_TYPE), $path);
    }

    /**
     * Get the file size of a given file.
     *
     * @param  string  $path
     */
    public function size(string $path): int
    {
        $this->settle($path);

        return filesize($path);
    }

    /**
     * Get the file's last modification time.
     *
     * @param  string  $path
     */
    public function lastModified(string $path): int
    {
        $this->settle($path);

        return filemtime($path);
    }

    /**
     * Determine if the given path is a directory.
     *
     * @param  string  $directory
     */
    public function isDirectory(string $directory): bool
    {
        $this->settle($directory);

        return is_dir($directory);
    }

    /**
     * Determine if the given path is a directory that does not contain any other files or directories.
     *
     * @param  string  $directory
     * @param  bool  $ignoreDotFiles
     */
    public function isEmptyDirectory(string $directory, bool $ignoreDotFiles = false): bool
    {
        $this->settle($directory);

        return ! Finder::create()->ignoreDotFiles($ignoreDotFiles)->in($directory)->depth(0)->hasResults();
    }

    /**
     * Determine if the given path is readable.
     *
     * @param  string  $path
     */
    public function isReadable(string $path): bool
    {
        $this->settle($path);

        return is_readable($path);
    }

    /**
     * Determine if the given path is writable.
     *
     * @param  string  $path
     */
    public function isWritable(string $path): bool
    {
        $this->settle($path);

        return is_writable($path);
    }

    /**
     * Determine if two files are the same by comparing their hashes.
     *
     * @param  string  $firstFile
     * @param  string  $secondFile
     */
    public function hasSameHash(string $firstFile, string $secondFile): bool
    {
        $this->settle($firstFile, $secondFile);

        // Laravel leans on @ to swallow hash_file()'s missing-file warning.
        // PHPUnit's error handler ignores suppression, and this suite runs with
        // failOnWarning, so check first instead. Same answer for every input.
        if (! is_file($firstFile) || ! is_file($secondFile)) {
            return false;
        }

        $hash = hash_file('xxh128', $firstFile);

        return $hash && hash_equals($hash, (string) hash_file('xxh128', $secondFile));
    }

    /**
     * Determine if the given path is a file.
     *
     * @param  string  $file
     */
    public function isFile(string $file): bool
    {
        $this->settle($file);

        return is_file($file);
    }

    /**
     * Find path names matching a given pattern.
     *
     * @param  string  $pattern
     * @param  int  $flags
     * @return array
     */
    public function glob(string $pattern, int $flags = 0): array
    {
        $this->settle(PathLanes::globRoot($pattern));

        // glob() reads the real filesystem only: inside a phar it finds nothing, so a packaged
        // app's own files (its migrations) are matched name by name instead.
        if (str_starts_with($pattern, 'phar://')) {
            return $this->globInPhar($pattern, $flags);
        }

        return glob($pattern, $flags);
    }

    /**
     * glob() for a pattern inside a phar: each segment with a wildcard is matched against the
     * names of the directory before it. GLOB_ONLYDIR and GLOB_NOSORT are honored; the result
     * is sorted otherwise, as glob() sorts.
     *
     * @return array<int, string>
     */
    private function globInPhar(string $pattern, int $flags): array
    {
        $segments = explode('/', substr($pattern, strlen('phar://')));
        $paths = ['phar:/'];

        foreach ($segments as $index => $segment) {
            $last = $index === array_key_last($segments);
            $matched = [];

            foreach ($paths as $path) {
                if (strpbrk($segment, '*?[') === false) {
                    $matched[] = $path.'/'.$segment;

                    continue;
                }

                foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $name) {
                    if ($name !== '.' && $name !== '..' && fnmatch($segment, $name, FNM_PERIOD)) {
                        $matched[] = $path.'/'.$name;
                    }
                }
            }

            $paths = $last ? array_filter($matched, fn (string $path): bool => ($flags & GLOB_ONLYDIR) ? is_dir($path) : file_exists($path)) : $matched;
        }

        $paths = array_values($paths);
        if (! ($flags & GLOB_NOSORT)) {
            sort($paths);
        }

        return $paths;
    }

    /**
     * Get an array of all files in a directory.
     *
     * @param  array<int, string>|string  $directory
     * @param  bool  $hidden
     * @return \Symfony\Component\Finder\SplFileInfo[]
     */
    public function files(array|string $directory, bool $hidden = false, array|string|int $depth = 0): array
    {
        $this->settle(...array_values((array) $directory));

        return iterator_to_array(
            Finder::create()->files()->ignoreDotFiles(! $hidden)->in($directory)->depth($depth)->sortByName(),
            false
        );
    }

    /**
     * Get every file from the given directory (recursive).
     *
     * @param  string  $directory
     * @param  bool  $hidden
     * @return \Symfony\Component\Finder\SplFileInfo[]
     */
    public function allFiles(string $directory, bool $hidden = false): array
    {
        return $this->files($directory, $hidden, []);
    }

    /**
     * Get every directory within a given directory.
     *
     * @param  string  $directory
     * @return array
     */
    public function directories(string $directory, array|string|int $depth = 0): array
    {
        $this->settle($directory);

        $directories = [];

        foreach (Finder::create()->in($directory)->directories()->depth($depth)->sortByName() as $dir) {
            $directories[] = $dir->getPathname();
        }

        return $directories;
    }

    /**
     * Get all the directories within a given directory (recursive).
     *
     * @return array
     */
    public function allDirectories(string $directory): array
    {
        return $this->directories($directory, []);
    }

    /**
     * Ensure a directory exists.
     *
     * @param  string  $path
     * @param  int  $mode
     * @param  bool  $recursive
     */
    public function ensureDirectoryExists(string $path, int $mode = 0755, bool $recursive = true): void
    {
        if (! $this->isDirectory($path)) {
            $this->makeDirectory($path, $mode, $recursive);
        }
    }

    /**
     * Create a directory.
     *
     * @param  string  $path
     * @param  int  $mode
     * @param  bool  $recursive
     * @param  bool  $force
     */
    public function makeDirectory(string $path, int $mode = 0755, bool $recursive = false, bool $force = false): bool
    {
        $this->settle($path);

        if ($force) {
            return @mkdir($path, $mode, $recursive);
        }

        return mkdir($path, $mode, $recursive);
    }

    /**
     * Move a directory.
     *
     * @param  string  $from
     * @param  string  $to
     * @param  bool  $overwrite
     */
    public function moveDirectory(string $from, string $to, bool $overwrite = false): bool
    {
        $this->settle($from, $to);

        if ($overwrite && $this->isDirectory($to) && ! $this->deleteDirectory($to)) {
            return false;
        }

        return @rename($from, $to) === true;
    }

    /**
     * Copy a directory from one location to another.
     *
     * @param  string  $directory
     * @param  string  $destination
     * @param  int|null  $options
     */
    public function copyDirectory(string $directory, string $destination, ?int $options = null): bool
    {
        $this->settle($directory, $destination);

        if (! $this->isDirectory($directory)) {
            return false;
        }

        $options = $options ?: FilesystemIterator::SKIP_DOTS;

        // If the destination directory does not actually exist, we will go ahead and
        // create it recursively, which just gets the destination prepared to copy
        // the files over. Once we make the directory we'll proceed the copying.
        $this->ensureDirectoryExists($destination, 0777);

        $items = new FilesystemIterator($directory, $options);

        foreach ($items as $item) {
            // As we spin through items, we will check to see if the current file is actually
            // a directory or a file. When it is actually a directory we will need to call
            // back into this function recursively to keep copying these nested folders.
            $target = $destination.'/'.$item->getBasename();

            if ($item->isDir()) {
                $path = $item->getPathname();

                if (! $this->copyDirectory($path, $target, $options)) {
                    return false;
                }
            }

            // If the current items is just a regular file, we will just copy this to the new
            // location and keep looping. If for some reason the copy fails we'll bail out
            // and return false, so the developer is aware that the copy process failed.
            elseif (! $this->copy($item->getPathname(), $target)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Recursively delete a directory.
     *
     * The directory itself may be optionally preserved.
     *
     * @param  string  $directory
     * @param  bool  $preserve
     */
    public function deleteDirectory(string $directory, bool $preserve = false): bool
    {
        $this->settle($directory);

        if (! $this->isDirectory($directory)) {
            return false;
        }

        $items = new FilesystemIterator($directory);

        foreach ($items as $item) {
            // If the item is a directory, we can just recurse into the function and
            // delete that sub-directory otherwise we'll just delete the file and
            // keep iterating through each file until the directory is cleaned.
            if ($item->isDir() && ! $item->isLink()) {
                $this->deleteDirectory($item->getPathname());
            }

            // If the item is just a file, we can go ahead and delete it since we're
            // just looping through and waxing every file in this directory
            // and calling directories recursively, so we delete the real path.
            else {
                $this->delete($item->getPathname());
            }
        }

        unset($items);

        if (! $preserve) {
            @rmdir($directory);
        }

        return true;
    }

    /**
     * Remove every directory within a given directory.
     *
     * @param  string  $directory
     */
    public function deleteDirectories(string $directory): bool
    {
        $this->settle($directory);

        $allDirectories = $this->directories($directory);

        if (! empty($allDirectories)) {
            foreach ($allDirectories as $directoryName) {
                $this->deleteDirectory($directoryName);
            }

            return true;
        }

        return false;
    }

    /**
     * Empty the specified directory of all files and folders.
     *
     * @param  string  $directory
     */
    public function cleanDirectory(string $directory): bool
    {
        return $this->deleteDirectory($directory, true);
    }

    /** $length bytes from $offset. Blocking, like everything here; a worker calls it so the caller isn't. */
    public function readRange(string $path, int $offset, int $length): string
    {
        $this->settle($path);

        $handle = fopen($path, 'rb') ?: throw new FileNotFoundException("File does not exist at path {$path}.");

        try {
            fseek($handle, $offset);
            return (string) stream_get_contents($handle, $length);
        } finally {
            fclose($handle);
        }
    }

    /**
     * This filesystem with every call run in a pool worker and answered by a promise.
     *
     * @param 'thread'|'process'|null $pool null: the thread pool when it is on, the process pool otherwise
     */
    public function via(?string $pool = null): OffloadedFiles
    {
        [$loop, $workers] = Offloader::pool($pool);

        return new OffloadedFiles(new Offloader($loop, $workers, $this->lanes ??= PathLanes::forLocal($loop), null));
    }

    /** A blocking call waits for the offloaded calls already made on its paths. */
    private function settle(string ...$paths): void
    {
        $this->lanes?->settle(array_values($paths));
    }
}
