<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Pterodactyl\Http\Middleware\AdminAuthenticate;

$lib = '/blueprint_extensions/prmeggupdater/lib';
if (!is_dir($lib)) {
    $lib = dirname(__DIR__) . '/lib';
}
require_once $lib . '/Settings.php';
require_once $lib . '/Registry.php';
require_once $lib . '/JobLog.php';
require_once $lib . '/FsWriter.php';
require_once $lib . '/VolumePatcher.php';
require_once $lib . '/UpdaterService.php';

// Blueprint mounts this file under /extensions/prmeggupdater
Route::middleware([AdminAuthenticate::class])->prefix('/api')->group(function () {
    Route::get('/profiles', function () {
        $profiles = array_map(static function ($p) {
            return [
                'id' => $p['id'],
                'name' => $p['name'] ?? $p['id'],
                'description' => $p['description'] ?? '',
                'enabled' => (bool) ($p['enabled'] ?? false),
            ];
        }, \PrmEggUpdater\Registry::all());

        return response()->json(['profiles' => $profiles]);
    });

    Route::get('/preview/{id}', function (string $id) {
        try {
            return response()->json(\PrmEggUpdater\UpdaterService::preview($id));
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    });

    Route::post('/run/{id}', function (Request $request, string $id) {
        $dry = $request->boolean('dry_run', false);
        try {
            $jobId = \PrmEggUpdater\UpdaterService::run($id, $dry);

            return response()->json(['job_id' => $jobId]);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    });

    Route::get('/job/{id}', function (string $id) {
        $job = \PrmEggUpdater\JobLog::get($id);
        if ($job === null) {
            return response()->json(['error' => 'not found'], 404);
        }

        return response()->json($job);
    });

    Route::get('/job-latest', function () {
        return response()->json(['job' => \PrmEggUpdater\JobLog::latest()]);
    });
});

Route::middleware([AdminAuthenticate::class])->post('/settings', function (Request $request) {
    $cfg = \PrmEggUpdater\Settings::get();
    $cfg['volume_root'] = trim((string) $request->input('volume_root', $cfg['volume_root']));
    $cfg['work_dir'] = trim((string) $request->input('work_dir', $cfg['work_dir']));
    $cfg['egg_id_nginx'] = (int) $request->input('egg_id_nginx', $cfg['egg_id_nginx']);
    $cfg['allow_run'] = $request->boolean('allow_run');
    \PrmEggUpdater\Settings::put($cfg);

    return redirect('/admin/extensions/prmeggupdater')->with('success', 'Ayarlar kaydedildi.');
});
