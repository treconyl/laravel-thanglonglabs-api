<?php

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The database queue re-reserves a job once `retry_after` passes. A job allowed to run longer than
 * that is picked up a second time while still running (double compose / double extract), and each
 * re-reservation burns an attempt.
 */
it('keeps every queued job timeout below the database queue retry_after', function () {
    $retryAfter = (int) config('queue.connections.database.retry_after');
    $offenders = [];

    foreach (File::allFiles(app_path('Jobs')) as $file) {
        $class = 'App\\Jobs\\'.Str::of($file->getRelativePathname())->replace(['/', '.php'], ['\\', ''])->toString();
        $reflection = new ReflectionClass($class);
        if (! $reflection->implementsInterface(ShouldQueue::class)) {
            continue;
        }

        $timeout = (int) ($reflection->getDefaultProperties()['timeout'] ?? 0);
        if ($timeout >= $retryAfter) {
            $offenders[] = "{$class} timeout={$timeout}";
        }
    }

    expect($offenders)->toBe([], "retry_after={$retryAfter}");
});
