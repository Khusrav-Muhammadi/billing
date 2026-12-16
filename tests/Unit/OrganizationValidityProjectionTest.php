<?php

use App\Services\Organizations\OrganizationValidityService;
use Illuminate\Support\Carbon;

function validUntil(string $from, array $monthly, float $balance): string
{
    return OrganizationValidityService::projectValidUntil(Carbon::parse($from), $monthly, $balance)->toDateString();
}

it('год оплаты даёт ровно год, несмотря на разную длину месяцев', function () {
    expect(validUntil('2027-01-01', [470.0, 250.0], 720 * 12 + 0.05))->toBe('2028-01-01');
});

it('остаток КП №326 без разовых услуг — до 13.08.2027', function () {
    expect(validUntil('2026-12-16', [470.0, 250.0], 13140 - 2949.677 - 4500))->toBe('2027-08-13');
});

it('нет денег или долг — отключение с первого дня', function () {
    expect(validUntil('2026-12-16', [720.0], 0))->toBe('2026-12-16')
        ->and(validUntil('2026-12-16', [720.0], -100))->toBe('2026-12-16');
});

it('остаток на неполный месяц', function () {
    expect(validUntil('2027-02-27', [280.0], 25))->toBe('2027-03-01');
});
