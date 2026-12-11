<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Saas\SaasPlan;
use Illuminate\Database\Seeder;

/**
 * The SaaS plans a new ISP can be put on. Safe in every environment: it holds no fake data, only adds a plan whose
 * code is missing, and never touches one you have already edited (change prices on the Plans page instead).
 */
class SaasPlanSeeder extends Seeder
{
    /** code => [name, price in poisha per month, included customers, limits] */
    public const PLANS = [
        'starter' => ['Starter', 500_000, 200, ['staff' => 10, 'routers' => 2]],
        'growth' => ['Growth', 1_200_000, 1000, ['staff' => 25, 'routers' => 8]],
        'business' => ['Business', 2_500_000, 5000, ['staff' => 60, 'routers' => 30]],
    ];

    public function run(): void
    {
        $this->plans();
    }

    /** @return array<string, SaasPlan> */
    public function plans(): array
    {
        $out = [];
        foreach (self::PLANS as $code => [$name, $price, $customers, $limits]) {
            $out[$code] = SaasPlan::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'price_minor' => $price, 'billing_period' => 'monthly', 'included_customers' => $customers, 'limits' => $limits, 'is_active' => true,
            ]);
        }

        return $out;
    }
}
