<?php

declare(strict_types=1);

namespace App\Domain\Operations;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** For uptime monitors and load balancers: the shared parts only, no ISP data and no tenant needed. */
final class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [];
        foreach (['database' => fn () => DB::connection('central')->selectOne('select 1 as ok'), 'cache' => fn () => Cache::put('health', 1, 10)] as $name => $probe) {
            try {
                $probe();
                $checks[$name] = 'ok';
            } catch (Throwable) {
                $checks[$name] = 'fail';
            }
        }
        $ok = ! in_array('fail', $checks, true);

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'checks' => $checks], $ok ? 200 : 503);
    }
}
