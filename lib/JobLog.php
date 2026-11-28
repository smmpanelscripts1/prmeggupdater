<?php

namespace PrmEggUpdater;

class JobLog
{
    public static function dir(): string
    {
        $dir = Settings::dataDir() . '/jobs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir;
    }

    public static function create(string $profileId, bool $dryRun): string
    {
        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $path = self::dir() . '/' . $id . '.json';
        $job = [
            'id' => $id,
            'profile_id' => $profileId,
            'dry_run' => $dryRun,
            'status' => 'running',
            'created_at' => date('c'),
            'updated_at' => date('c'),
            'lines' => [],
            'summary' => [
                'matched' => 0,
                'synced' => 0,
                'restarted' => 0,
                'failed' => 0,
            ],
        ];
        self::write($path, $job);

        return $id;
    }

    public static function path(string $id): string
    {
        return self::dir() . '/' . preg_replace('/[^a-zA-Z0-9._-]/', '', $id) . '.json';
    }

    public static function get(string $id): ?array
    {
        $path = self::path($id);
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function latest(): ?array
    {
        $files = glob(self::dir() . '/*.json') ?: [];
        if ($files === []) {
            return null;
        }
        rsort($files);
        $decoded = json_decode((string) file_get_contents($files[0]), true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function append(string $id, string $line): void
    {
        $path = self::path($id);
        $job = self::get($id);
        if ($job === null) {
            return;
        }
        $job['lines'][] = '[' . date('H:i:s') . '] ' . $line;
        if (count($job['lines']) > 2000) {
            $job['lines'] = array_slice($job['lines'], -2000);
        }
        $job['updated_at'] = date('c');
        self::write($path, $job);
    }

    public static function finish(string $id, string $status, array $summary = []): void
    {
        $path = self::path($id);
        $job = self::get($id);
        if ($job === null) {
            return;
        }
        $job['status'] = $status;
        $job['summary'] = array_merge($job['summary'] ?? [], $summary);
        $job['updated_at'] = date('c');
        $job['finished_at'] = date('c');
        self::write($path, $job);
    }

    private static function write(string $path, array $job): void
    {
        file_put_contents($path, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }
}
