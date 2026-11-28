<?php

namespace PrmEggUpdater;

class VolumePatcher
{
    public static function syncFiles(string $srcRoot, string $volRoot, array $files, array $dirs, bool $dryRun, callable $log): void
    {
        foreach ($files as $rel) {
            $rel = ltrim(str_replace('\\', '/', (string) $rel), '/');
            $from = $srcRoot . '/' . $rel;
            $to = $volRoot . '/' . $rel;
            if (!is_file($from)) {
                $log("MISS file $rel");
                continue;
            }
            if ($dryRun) {
                $log("DRY copy $rel");
                continue;
            }
            try {
                FsWriter::copyFile($from, $to);
                $log("OK copy $rel");
            } catch (\Throwable $e) {
                $log('FAIL copy ' . $rel . ': ' . $e->getMessage());
                throw $e;
            }
        }

        foreach ($dirs as $rel) {
            $rel = ltrim(str_replace('\\', '/', (string) $rel), '/');
            $from = $srcRoot . '/' . $rel;
            $to = $volRoot . '/' . $rel;
            if (!is_dir($from)) {
                $log("MISS dir $rel");
                continue;
            }
            if ($dryRun) {
                $log("DRY sync-dir $rel");
                continue;
            }
            try {
                FsWriter::copyTree($from, $to);
                $log("OK sync-dir $rel");
            } catch (\Throwable $e) {
                $log('FAIL sync-dir ' . $rel . ': ' . $e->getMessage());
                throw $e;
            }
        }
    }

    public static function applyPatch(string $volRoot, array $patch, bool $dryRun, callable $log): void
    {
        if ($patch === []) {
            return;
        }

        if (!empty($patch['server_tokens_off'])) {
            $nginxConf = $volRoot . '/nginx/nginx.conf';
            if (is_file($nginxConf)) {
                if ($dryRun) {
                    $log('DRY server_tokens off');
                } else {
                    $raw = (string) file_get_contents($nginxConf);
                    $raw = preg_replace('/^[ \t]*#?[ \t]*server_tokens\s+[^;]+;/m', "\tserver_tokens off;", $raw, 1, $count);
                    if (!$count) {
                        $raw = preg_replace('/http\s*\{/', "http {\n\tserver_tokens off;", $raw, 1);
                    }
                    FsWriter::put($nginxConf, $raw);
                    $log('OK server_tokens off');
                }
            }
        }

        $includes = $patch['ensure_includes'] ?? [];
        $backupDeny = !empty($patch['ensure_backup_deny']);
        foreach (glob($volRoot . '/nginx/conf.d/*.conf') ?: [] as $conf) {
            $raw = (string) file_get_contents($conf);
            if (!str_contains($raw, 'server {')) {
                continue;
            }
            $changed = false;
            foreach ($includes as $line) {
                $line = trim((string) $line);
                if ($line === '' || str_contains($raw, $line)) {
                    continue;
                }
                $inject = '    ' . $line . "\n";
                $raw = self::injectBeforeLastBrace($raw, $inject);
                $changed = true;
                $log(($dryRun ? 'DRY' : 'OK') . ' include → ' . basename($conf) . ': ' . $line);
            }
            if ($backupDeny && !str_contains($raw, 'bak|backup|old|orig|save')) {
                $block = "    location ~* \\.(bak|backup|old|orig|save|swp|sql|dist|tmp|temp)$ {\n        deny all;\n    }\n";
                $raw = self::injectBeforeLastBrace($raw, $block);
                $changed = true;
                $log(($dryRun ? 'DRY' : 'OK') . ' backup-deny → ' . basename($conf));
            }
            if ($changed && !$dryRun) {
                FsWriter::put($conf, $raw);
            }
        }

        $phpIni = $patch['php_ini'] ?? [];
        $iniPath = $volRoot . '/php/php.ini';
        if ($phpIni !== [] && is_file($iniPath)) {
            if ($dryRun) {
                $log('DRY php.ini ' . implode(',', array_keys($phpIni)));
            } else {
                $raw = (string) file_get_contents($iniPath);
                foreach ($phpIni as $key => $value) {
                    $key = (string) $key;
                    $value = (string) $value;
                    $pattern = '/^' . preg_quote($key, '/') . '\s*=.*$/m';
                    if (preg_match($pattern, $raw)) {
                        $raw = preg_replace($pattern, $key . ' = ' . $value, $raw, 1);
                    } else {
                        $raw .= "\n{$key} = {$value}\n";
                    }
                }
                FsWriter::put($iniPath, $raw);
                $log('OK php.ini patched');
            }
        }

        $flags = $patch['php_pool_flags'] ?? [];
        $pool = $volRoot . '/php/pool.d/www.conf';
        if ($flags !== [] && is_file($pool)) {
            if ($dryRun) {
                $log('DRY php-fpm pool flags');
            } else {
                $raw = (string) file_get_contents($pool);
                foreach ($flags as $line) {
                    $line = trim((string) $line);
                    if ($line === '') {
                        continue;
                    }
                    $key = trim(explode('=', $line, 2)[0]);
                    $pattern = '/^;?\s*' . preg_quote($key, '/') . '\s*=.*$/m';
                    if (preg_match($pattern, $raw)) {
                        $raw = preg_replace($pattern, $line, $raw, 1);
                    } else {
                        $raw .= "\n{$line}\n";
                    }
                }
                FsWriter::put($pool, $raw);
                $log('OK php-fpm pool flags');
            }
        }
    }

    private static function injectBeforeLastBrace(string $raw, string $inject): string
    {
        $pos = strrpos($raw, '}');
        if ($pos === false) {
            return $raw . "\n" . $inject;
        }

        return substr($raw, 0, $pos) . $inject . substr($raw, $pos);
    }
}
