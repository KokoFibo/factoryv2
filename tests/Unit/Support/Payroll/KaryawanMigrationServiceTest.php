<?php

use App\Support\Payroll\KaryawanMigrationService;
use Tests\TestCase;

uses(TestCase::class);

test('source database comes from database configuration', function () {
    config()->set('database.source_database', ' legacy_payroll ');

    expect((new KaryawanMigrationService)->sourceDatabase())
        ->toBe('legacy_payroll');
});

test('source database must be configured', function () {
    config()->set('database.source_database', null);

    expect(fn () => (new KaryawanMigrationService)->sourceDatabase())
        ->toThrow(RuntimeException::class, 'DB_SOURCE_DATABASE belum dikonfigurasi.');
});

test('master data payload preserves the source id only when requested', function (bool $preserveSourceIds, array $expectedPayload) {
    $method = new ReflectionMethod(KaryawanMigrationService::class, 'masterDataPayload');
    $method->setAccessible(true);

    $payload = $method->invoke(
        new KaryawanMigrationService,
        ['name' => 'Company A'],
        (object) ['id' => '42'],
        $preserveSourceIds,
    );

    expect($payload)->toBe($expectedPayload);
})->with([
    'preserve source id' => [true, ['id' => 42, 'name' => 'Company A']],
    'generate target id' => [false, ['name' => 'Company A']],
]);
