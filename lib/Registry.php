<?php

namespace PrmEggUpdater;

class Registry
{
    public static function profilesDir(): string
    {
        return Settings::dataDir() . '/profiles';
    }

    /** @return array<int, array<string, mixed>> */
    public static function all(): array
    {
        $dir = self::profilesDir();
        if (!is_dir($dir)) {
            return [];
        }

        $out = [];
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            $base = basename($file);
            if (substr($base, -13) === '.example.json') {
                continue;
            }
            $decoded = json_decode((string) file_get_contents($file), true);
            if (!is_array($decoded) || empty($decoded['id'])) {
                continue;
            }
            $decoded['_file'] = $file;
            $out[] = $decoded;
        }

        usort($out, static fn ($a, $b) => strcmp((string) $a['id'], (string) $b['id']));

        return $out;
    }

    public static function get(string $id): ?array
    {
        foreach (self::all() as $profile) {
            if (($profile['id'] ?? '') === $id) {
                return $profile;
            }
        }

        return null;
    }
}
