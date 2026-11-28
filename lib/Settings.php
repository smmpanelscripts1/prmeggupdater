<?php

namespace PrmEggUpdater;

class Settings
{
    public static function root(): string
    {
        $candidates = [
            '/blueprint_extensions/prmeggupdater',
            dirname(__DIR__),
        ];
        foreach ($candidates as $dir) {
            if (is_dir($dir) && is_file($dir . '/conf.yml')) {
                return $dir;
            }
        }

        return dirname(__DIR__);
    }

    public static function dataDir(): string
    {
        // Prefer live mount; Blueprint also mirrors data -> private/
        $candidates = [
            self::root() . '/data',
            '/app/.blueprint/extensions/prmeggupdater/private',
            dirname(__DIR__) . '/private',
        ];
        foreach ($candidates as $dir) {
            if (is_dir($dir) && (is_dir($dir . '/profiles') || is_writable(dirname($dir)))) {
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                return $dir;
            }
        }

        $dir = self::root() . '/data';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir;
    }

    public static function defaults(): array
    {
        $volumeRoot = '/var/lib/pterodactyl/volumes';
        // Local Peto docker-compose mounts Wings volumes here
        if (is_dir('/peto-volumes')) {
            $volumeRoot = '/peto-volumes';
        }

        return [
            'volume_root' => $volumeRoot,
            // Clone into container /tmp (writable by php-fpm). Volume writes use docker stdin.
            'work_dir' => '/tmp/prmeggupdater',
            'egg_id_nginx' => 17,
            'allow_run' => true,
        ];
    }

    public static function path(): string
    {
        return self::dataDir() . '/settings.json';
    }

    public static function get(): array
    {
        $defaults = self::defaults();
        $path = self::path();
        if (!is_file($path)) {
            return $defaults;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $defaults;
        }

        return array_merge($defaults, $decoded);
    }

    public static function put(array $cfg): void
    {
        $merged = array_merge(self::defaults(), $cfg);
        file_put_contents(
            self::path(),
            json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }
}
