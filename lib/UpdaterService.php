<?php

namespace PrmEggUpdater;

use Illuminate\Support\Facades\DB;
use Throwable;

class UpdaterService
{
    public static function preview(string $profileId): array
    {
        $profile = Registry::get($profileId);
        if ($profile === null) {
            throw new \RuntimeException('Profile not found: ' . $profileId);
        }
        $cfg = Settings::get();
        $targets = self::discoverTargets($profile, $cfg);

        return [
            'profile' => [
                'id' => $profile['id'],
                'name' => $profile['name'] ?? $profile['id'],
                'enabled' => (bool) ($profile['enabled'] ?? false),
            ],
            'volume_root' => $cfg['volume_root'],
            'matched' => count($targets),
            'targets' => array_map(static function ($t) {
                return [
                    'uuid' => $t['uuid'],
                    'name' => $t['name'],
                    'egg_id' => $t['egg_id'],
                    'image' => $t['image'],
                    'volume' => $t['volume'],
                    'running' => $t['running'],
                ];
            }, $targets),
        ];
    }

    public static function run(string $profileId, bool $dryRun = false): string
    {
        $profile = Registry::get($profileId);
        if ($profile === null) {
            throw new \RuntimeException('Profile not found: ' . $profileId);
        }
        if (empty($profile['enabled'])) {
            throw new \RuntimeException('Profile disabled: ' . $profileId);
        }

        $cfg = Settings::get();
        if (!$dryRun && empty($cfg['allow_run'])) {
            throw new \RuntimeException('Runs disabled in settings (allow_run=false)');
        }

        @set_time_limit(0);
        @ignore_user_abort(true);

        $jobId = JobLog::create($profileId, $dryRun);
        $log = static function (string $line) use ($jobId): void {
            JobLog::append($jobId, $line);
        };

        $summary = ['matched' => 0, 'synced' => 0, 'restarted' => 0, 'failed' => 0];

        try {
            $log(($dryRun ? 'DRY-RUN' : 'RUN') . ' profile=' . $profileId);
            $src = self::fetchSource($profile, $cfg, $log);
            $targets = self::discoverTargets($profile, $cfg);
            $summary['matched'] = count($targets);
            $log('matched targets: ' . count($targets));

            foreach ($targets as $t) {
                $uuid = $t['uuid'];
                try {
                    $log('---- ' . $uuid . ' (' . $t['name'] . ') ----');
                    VolumePatcher::syncFiles(
                        $src,
                        $t['volume'],
                        $profile['sync']['files'] ?? [],
                        $profile['sync']['dirs'] ?? [],
                        $dryRun,
                        $log
                    );
                    VolumePatcher::applyPatch($t['volume'], $profile['patch'] ?? [], $dryRun, $log);
                    $summary['synced']++;

                    if (!$dryRun && (($profile['restart']['mode'] ?? '') === 'docker_name_uuid')) {
                        if (self::dockerRestart($uuid, $log)) {
                            $summary['restarted']++;
                        }
                    }
                } catch (Throwable $e) {
                    $summary['failed']++;
                    $log('FAIL ' . $uuid . ': ' . $e->getMessage());
                }
            }

            if (!$dryRun) {
                $wait = (int) ($profile['restart']['wait_seconds'] ?? 0);
                if ($wait > 0) {
                    $log('wait ' . $wait . 's');
                    sleep(max(0, min($wait, 60)));
                }
            }

            JobLog::finish($jobId, 'ok', $summary);
            $log('DONE matched=' . $summary['matched'] . ' synced=' . $summary['synced'] . ' restarted=' . $summary['restarted'] . ' failed=' . $summary['failed']);
        } catch (Throwable $e) {
            $summary['failed']++;
            JobLog::append($jobId, 'FATAL: ' . $e->getMessage());
            JobLog::finish($jobId, 'error', $summary);
        }

        return $jobId;
    }

    /** @return array<int, array<string, mixed>> */
    private static function discoverTargets(array $profile, array $cfg): array
    {
        $volumeRoot = rtrim((string) $cfg['volume_root'], '/');
        $eggIds = array_map('intval', $profile['match']['egg_ids'] ?? []);
        $imageNeedles = $profile['match']['docker_image_contains'] ?? [];
        $marker = (string) ($profile['match']['volume_marker'] ?? '');

        // Prefer panel settings egg id for nginx profile if set
        if (($profile['id'] ?? '') === 'nginx-egg' && !empty($cfg['egg_id_nginx'])) {
            $eggIds[] = (int) $cfg['egg_id_nginx'];
            $eggIds = array_values(array_unique($eggIds));
        }

        $rows = [];
        try {
            $q = DB::table('servers')->select(['uuid', 'name', 'egg_id', 'image', 'status', 'node_id']);
            if ($eggIds !== []) {
                $q->whereIn('egg_id', $eggIds);
            }
            $rows = $q->orderBy('name')->get()->all();
        } catch (Throwable $e) {
            // Fallback: scan volumes only
            $rows = [];
        }

        $out = [];
        $seen = [];

        foreach ($rows as $row) {
            $uuid = (string) ($row->uuid ?? '');
            if ($uuid === '' || isset($seen[$uuid])) {
                continue;
            }
            $image = (string) ($row->image ?? '');
            if ($imageNeedles !== [] && $eggIds === []) {
                $ok = false;
                foreach ($imageNeedles as $n) {
                    if ($n !== '' && stripos($image, (string) $n) !== false) {
                        $ok = true;
                        break;
                    }
                }
                if (!$ok) {
                    continue;
                }
            }
            $vol = $volumeRoot . '/' . $uuid;
            if ($marker !== '' && !is_file($vol . '/' . ltrim($marker, '/'))) {
                continue;
            }
            if (!is_dir($vol)) {
                continue;
            }
            $seen[$uuid] = true;
            $out[] = [
                'uuid' => $uuid,
                'name' => (string) ($row->name ?? $uuid),
                'egg_id' => (int) ($row->egg_id ?? 0),
                'image' => $image,
                'volume' => $vol,
                'running' => self::dockerRunning($uuid),
            ];
        }

        // Also pick orphan volumes that match marker + image needles via folder scan
        foreach (glob($volumeRoot . '/*', GLOB_ONLYDIR) ?: [] as $vol) {
            $uuid = basename($vol);
            if (isset($seen[$uuid])) {
                continue;
            }
            if ($marker !== '' && !is_file($vol . '/' . ltrim($marker, '/'))) {
                continue;
            }
            // require start-modules.sh as nginx-egg hint when no DB row
            if (!is_file($vol . '/start-modules.sh')) {
                continue;
            }
            $seen[$uuid] = true;
            $out[] = [
                'uuid' => $uuid,
                'name' => $uuid,
                'egg_id' => 0,
                'image' => '',
                'volume' => $vol,
                'running' => self::dockerRunning($uuid),
            ];
        }

        return $out;
    }

    private static function fetchSource(array $profile, array $cfg, callable $log): string
    {
        $source = $profile['source'] ?? [];
        $type = (string) ($source['type'] ?? 'git');
        if ($type !== 'git') {
            throw new \RuntimeException('Unsupported source type: ' . $type);
        }
        $repo = (string) ($source['repo'] ?? '');
        $ref = (string) ($source['ref'] ?? 'main');
        if ($repo === '') {
            throw new \RuntimeException('source.repo missing');
        }

        $base = rtrim((string) $cfg['work_dir'], '/') . '/' . preg_replace('/[^a-zA-Z0-9._-]/', '', (string) $profile['id']);
        // Unique dir each run so a stuck root-owned clone cannot block us.
        $work = $base . '-' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        if (is_dir($base)) {
            try {
                FsWriter::rmrf($base);
                $log('cleaned old workdir ' . $base);
            } catch (Throwable $e) {
                $log('warn cleanup ' . $base . ': ' . $e->getMessage());
            }
        }
        @mkdir(dirname($work), 0777, true);
        @chmod(dirname($work), 0777);
        $log('git clone --depth 1 --branch ' . $ref . ' ' . $repo);
        $cmd = 'git clone --depth 1 --branch ' . escapeshellarg($ref) . ' ' . escapeshellarg($repo) . ' ' . escapeshellarg($work) . ' 2>&1';
        $out = self::exec($cmd, $log);
        if (!is_dir($work) || !is_file($work . '/.git/HEAD')) {
            $log('retry clone without --branch');
            try {
                FsWriter::rmrf($work);
            } catch (Throwable $e) {
                // ignore
            }
            $out = self::exec('git clone --depth 1 ' . escapeshellarg($repo) . ' ' . escapeshellarg($work) . ' 2>&1', $log);
        }
        if (!is_dir($work) || !is_file($work . '/nginx/snippets/prm-errors.conf')) {
            throw new \RuntimeException('git clone failed / incomplete: ' . $out);
        }

        return $work;
    }

    private static function dockerRunning(string $uuid): bool
    {
        $cmd = 'docker ps --format "{{.Names}}" 2>/dev/null | grep -Fx ' . escapeshellarg($uuid);
        $out = trim((string) shell_exec($cmd));

        return $out === $uuid;
    }

    private static function dockerRestart(string $uuid, callable $log): bool
    {
        $exists = trim((string) shell_exec('docker ps -a --format "{{.Names}}" 2>/dev/null | grep -Fx ' . escapeshellarg($uuid)));
        if ($exists !== $uuid) {
            $log('skip restart (no container): ' . $uuid);
            return false;
        }
        $log('docker restart ' . $uuid);
        $code = 0;
        self::exec('docker restart ' . escapeshellarg($uuid) . ' 2>&1', $log, $code);

        return $code === 0;
    }

    private static function exec(string $cmd, callable $log, ?int &$code = null): string
    {
        $out = [];
        $exit = 0;
        exec($cmd, $out, $exit);
        $code = $exit;
        $text = implode("\n", $out);
        if ($text !== '') {
            foreach (explode("\n", $text) as $line) {
                if (trim($line) !== '') {
                    $log($line);
                }
            }
        }
        if ($exit !== 0) {
            $log('exit=' . $exit . ' cmd=' . $cmd);
        }

        return $text;
    }
}
