<?php

namespace Tests\Unit;

use App\Helpers\RecordDate;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecordDateTest extends TestCase
{
    /**
     * @param string|null $birthDate
     * @param string $referenceDate
     * @param int|null $years
     * @return void
     */
    #[DataProvider('birthDates')]
    public function testCompletedYearsAtReferenceDate(?string $birthDate, string $referenceDate, ?int $years): void
    {
        $this->assertSame($years, RecordDate::completedYearsAt($birthDate, CarbonImmutable::parse($referenceDate)));
    }

    /**
     * @return array<string, array{string|null, string, int|null}>
     */
    public static function birthDates(): array
    {
        return [
            'same day' => ['2026-01-01', '2026-01-01', 0],
            'unpadded month' => ['2026-1-01', '2026-01-01', null],
            'under six until tomorrow' => ['2020-01-02', '2026-01-01', 5],
            'six today, Dutch input format' => ['01-01-2020', '2026-01-01', 6],
            'below minimum of four' => ['2022-01-02', '2026-01-01', 3],
            'minimum of four' => ['2022-01-01', '2026-01-01', 4],
            'maximum of eleven' => ['2014-01-02', '2026-01-01', 11],
            'above maximum of eleven' => ['2014-01-01', '2026-01-01', 12],
            'missing' => [null, '2026-01-01', null],
            'future' => ['2026-01-02', '2026-01-01', null],
            'invalid date' => ['2021-02-29', '2026-01-01', null],
            'leap birthday still ahead' => ['2020-02-29', '2025-02-28', 4],
            'leap birthday on March first' => ['2020-02-29', '2025-03-01', 5],
        ];
    }
}
