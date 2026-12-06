<?php

declare(strict_types=1);
use App\Domain\Ledger\Models\Journal;
use App\Domain\Tenancy\Models\TenantModel;

arch('financial modules never use float math or number formatting')
    ->expect(['App\Domain\Ledger', 'App\Domain\Billing', 'App\Domain\Payments'])
    ->not->toUse(['round', 'floor', 'ceil', 'number_format', 'floatval', 'doubleval']);

arch('ledger models are tenant models')
    ->expect('App\Domain\Ledger\Models')->toExtend(TenantModel::class);

arch('only the ledger service writes journals')
    ->expect(Journal::class)
    ->toOnlyBeUsedIn(['App\Domain\Ledger', 'Tests']);
