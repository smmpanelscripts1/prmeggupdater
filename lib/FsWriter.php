<?php

namespace PrmEggUpdater;

/**
 * Write/copy into Wings volumes.
 * PHP-FPM often cannot write uid 988 mounts; fall back to root alpine via docker.sock.
 * Nested docker (panel → host docker) must bind the *host* path, not the in-container mount.
 */
class FsWriter
{
    public static function put(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !self::mkdirp($dir)) {
            throw new \RuntimeException('mkdir failed: ' . $dir);
        }

        if (@file_put_contents($path, $contents) !== false) {
            return;
        }

        self::dockerPut($path, $contents);
    }

    public static function copyFile(string $from, string $to): void
    {
        if (!is_file($from)) {
            throw new \RuntimeException('source missing: ' . $from);
        }
        $dir = dirname($to);
        if (!is_dir($dir) && !self::mkdirp($dir)) {
            throw new \RuntimeException('mkdir failed: ' . $dir);
        }

        if (@copy($from, $to)) {
            return;
        }

        self::dockerPut($to, (string) file_get_contents($from));
    }

    public static function copyTree(string $from, string $to): void
    {
        if (!is_dir($from)) {
            throw new \RuntimeException('source dir missing: ' . $from);
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            $rel = str_replace('\\', '/', $it->getSubPathName());
            $target = rtrim($to, '/\\') . '/' . $rel;
            if ($item->isDir()) {
                self::mkdirp($target);
            } else {
                self::copyFile($item->getPathname(), $target);
            }
        }
    }

    public static function mkdirp(string $dir): bool
    {
        if (is_dir($dir)) {
            return true;
        }
        if (@mkdir($dir, 0755, true) || is_dir($dir)) {
            return true;
        }

        $existing = $dir;
        while ($existing !== '/' && $existing !== '' && !is_dir($existing)) {
            $existing = dirname($existing);
        }
        if ($existing === '/' || $existing === '.') {
            return false;
        }
        $rel = ltrim(substr($dir, strlen(rtrim($existing, '/'))), '/');
        if ($rel === '') {
            return is_dir($dir);
        }

        $hostExisting = self::hostPath($existing);
        $cmd = 'docker run --rm -v ' . escapeshellarg($hostExisting . ':/base')
            . ' alpine:3.20 mkdir -p ' . escapeshellarg('/base/' . $rel) . ' 2>&1';
        exec($cmd, $out, $code);

        return $code === 0 && is_dir($dir);
    }

    public static function rmrf(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }
        self::nativeRmrf($path);
        if (!file_exists($path)) {
            return;
        }

        $parent = dirname($path);
        $base = basename($path);
        if (is_dir($parent)) {
            $cmd = 'docker run --rm -v ' . escapeshellarg(self::hostPath($parent) . ':/parent')
                . ' alpine:3.20 rm -rf ' . escapeshellarg('/parent/' . $base) . ' 2>&1';
            exec($cmd, $out, $code);
        }
        if (file_exists($path)) {
            @chmod($path, 0777);
            self::nativeRmrf($path);
        }
        if (file_exists($path)) {
            throw new \RuntimeException('rmrf failed: ' . $path);
        }
    }

    /**
     * Map an in-container path to the host path Docker Desktop/Linux will bind.
     */
    public static function hostPath(string $path): string
    {
        $path = self::normalizePath($path);
        static $cache = [];
        if (isset($cache[$path])) {
            return $cache[$path];
        }

        $best = null;
        $bestLen = -1;
        foreach (self::bindMounts() as $destination => $source) {
            $destination = self::normalizePath($destination);
            if ($destination !== '/' && str_starts_with($path, $destination) && strlen($destination) > $bestLen) {
                $best = [$destination, rtrim(str_replace('\\', '/', $source), '/')];
                $bestLen = strlen($destination);
            }
        }

        if ($best !== null) {
            [$destination, $source] = $best;
            $rel = ltrim(substr($path, strlen($destination)), '/');
            $host = $source;
            if ($rel !== '') {
                $host .= '/' . $rel;
            }

            return $cache[$path] = $host;
        }

        return $cache[$path] = $path;
    }

    /** @return array<string, string> destination => source */
    private static function bindMounts(): array
    {
        static $map = null;
        if (is_array($map)) {
            return $map;
        }
        $map = [];

        $id = trim((string) @file_get_contents('/etc/hostname'));
        if ($id !== '') {
            $json = trim((string) shell_exec(
                'docker inspect ' . escapeshellarg($id) . ' --format "{{json .Mounts}}" 2>/dev/null'
            ));
            $mounts = json_decode($json, true);
            if (is_array($mounts)) {
                foreach ($mounts as $m) {
                    if (!is_array($m)) {
                        continue;
                    }
                    $dst = (string) ($m['Destination'] ?? '');
                    $src = (string) ($m['Source'] ?? '');
                    if ($dst !== '' && $src !== '') {
                        $map[$dst] = $src;
                    }
                }
            }
        }

        // Fallbacks for local Peto / typical Wings layouts
        if (!isset($map['/peto-volumes']) && is_dir('/peto-volumes')) {
            foreach ([
                '/run/desktop/mnt/host/d/PETO-FILES/volumes',
                '/host/peto-volumes',
            ] as $guess) {
                if (is_dir($guess)) {
                    $map['/peto-volumes'] = $guess;
                    break;
                }
            }
        }
        if (!isset($map['/var/lib/pterodactyl/volumes']) && is_dir('/var/lib/pterodactyl/volumes')) {
            $map['/var/lib/pterodactyl/volumes'] = '/var/lib/pterodactyl/volumes';
        }

        return $map;
    }

    private static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        // resolve .. and .
        $parts = [];
        foreach (explode('/', $path) as $p) {
            if ($p === '' || $p === '.') {
                continue;
            }
            if ($p === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $p;
        }
        $out = '/' . implode('/', $parts);
        if (str_starts_with($path, '/') && $out === '') {
            return '/';
        }

        return $out === '' ? '/' : $out;
    }

    private static function dockerPut(string $path, string $contents): void
    {
        $dir = dirname($path);
        $base = basename($path);
        if (!is_dir($dir) && !self::mkdirp($dir)) {
            throw new \RuntimeException('mkdir failed for docker put: ' . $dir);
        }

        $hostDir = self::hostPath($dir);
        $cmd = 'docker run --rm -i -v ' . escapeshellarg($hostDir . ':/out')
            . ' alpine:3.20 sh -c ' . escapeshellarg('cat > ' . escapeshellarg('/out/' . $base));

        $desc = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $desc, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('proc_open failed for docker put');
        }
        fwrite($pipes[0], $contents);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        clearstatcache(true, $path);
        if ($code !== 0 || !is_file($path)) {
            throw new \RuntimeException(
                'docker put failed → ' . $path . ' (host=' . $hostDir . '): exit=' . $code
                . ' ' . trim($stdout . ' ' . $stderr)
            );
        }
    }

    private static function nativeRmrf(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }
}
