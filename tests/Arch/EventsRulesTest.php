<?php

declare(strict_types=1);

use App\Domain\Events\EventConsumer;

it('has no event consumer that writes journals (docs/14 §8.2 #9)', function () {
    $consumers = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = str_replace(['/', '\\'], '\\', substr($file->getPathname(), strlen(app_path()) + 1));
        $class = 'App\\'.substr($relative, 0, -4);
        if (class_exists($class) && is_subclass_of($class, EventConsumer::class)) {
            $consumers[$class] = file_get_contents($file->getPathname());
        }
    }

    foreach ($consumers as $class => $source) {
        expect($source)->not->toMatch('/LedgerService|Ledger\\\\Models|JournalData|JournalLine/', "{$class} must not touch the ledger");
    }
    expect(true)->toBeTrue(); // vacuously true until the first consumer exists
});
