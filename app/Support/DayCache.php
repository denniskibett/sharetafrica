<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Day-long figures (Revenue share, Website analytics…) computed once and kept for 6 hours (you asked, 2 Dec), so a
 * busy day doesn't recompute them on every visit. ?refresh=1 on the page recomputes at once. Each value carries the
 * time it was computed, shown on the page ("Figures as of 10:42 · Refresh").
 */
final class DayCache
{
    public const HOURS = 6;

    /** @return array{0: mixed, 1: \Carbon\Carbon} the value and when it was computed */
    public static function remember(string $key, \Closure $compute): array
    {
        $key = 'day6h:'.$key;
        if (request()->boolean('refresh')) {
            Cache::forget($key);
        }
        $hit = Cache::remember($key, now()->addHours(self::HOURS), fn () => ['at' => now()->toIso8601String(), 'value' => $compute()]);

        return [$hit['value'], \Carbon\Carbon::parse($hit['at'])];
    }

    /** Every 6 hours: delete expired cache files (the file cache only drops one when it is read again). */
    public static function pruneFiles(): int
    {
        $dir = storage_path('framework/cache/data');
        if (! is_dir($dir)) {
            return 0;
        }
        $gone = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $expires = (int) @file_get_contents($file->getPathname(), false, null, 0, 10);
            if ($expires > 0 && $expires < time() && @unlink($file->getPathname())) {
                $gone++;
            }
        }

        return $gone;
    }
}
