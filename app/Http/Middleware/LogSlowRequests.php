<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class LogSlowRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $start = microtime(true);
        $queries = [];

        DB::listen(function ($query) use (&$queries) {
            $queries[] = ['sql' => $query->sql, 'ms' => round($query->time, 1)];
        });

        $response = $next($request);

        $ms = (int) round((microtime(true) - $start) * 1000);
        $count = count($queries);

        $response->headers->set('X-Response-Time', $ms.'ms');
        $response->headers->set('X-Query-Count', (string) $count);

        $slowMs = (int) env('SLOW_REQUEST_MS', 800);
        $manyQueries = (int) env('SLOW_REQUEST_QUERIES', 60);

        if ($ms >= $slowMs || $count >= $manyQueries) {
            $slowest = collect($queries)->sortByDesc('ms')->take(5)->values()->all();

            // Same SQL repeated many times = a query inside a loop (N+1)
            $repeated = collect($queries)
                ->groupBy('sql')
                ->map->count()
                ->filter(fn ($n) => $n >= 10)
                ->sortDesc()
                ->take(5)
                ->all();

            Log::build([
                'driver' => 'single',
                'path' => storage_path('logs/slow-requests.log'),
            ])->warning(sprintf('%s %s · %dms · %d queries', $request->method(), $request->path(), $ms, $count), [
                'slowest_queries' => $slowest,
                'repeated_queries' => $repeated,
            ]);
        }

        return $response;
    }
}
