<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;

trait ResolvesActor
{
    private function actor(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
