<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SettingsService;
use App\Support\WorkDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WorkDayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function moments(): array
    {
        return [
            '05:59 belongs to the previous day' => ['2026-12-02 05:59:59', '2026-12-01'],
            '06:00 starts the new day' => ['2026-12-02 06:00:00', '2026-12-02'],
            '02:00 belongs to the previous day' => ['2026-12-02 02:00:00', '2026-12-01'],
            'midnight belongs to the previous day' => ['2026-12-02 00:00:00', '2026-12-01'],
            '23:59 is the same day' => ['2026-12-02 23:59:59', '2026-12-02'],
            'across a month' => ['2026-12-01 03:00:00', '2026-11-30'],
        ];
    }

    #[Test]
    #[DataProvider('moments')]
    public function a_moment_belongs_to_the_work_day_that_started_at_06_00(string $moment, string $workDay): void
    {
        $this->travelTo(CarbonImmutable::parse($moment, 'Asia/Damascus'));

        $this->assertSame($workDay, app(WorkDay::class)->current()->toDateString());
        $this->assertSame($workDay, app(WorkDay::class)->of(CarbonImmutable::parse($moment, 'Asia/Damascus'))->toDateString());
    }

    #[Test]
    public function a_work_day_runs_from_06_00_to_the_next_06_00(): void
    {
        [$start, $end] = app(WorkDay::class)->rangeFor('2026-12-02');

        $this->assertSame('2026-12-02 06:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-03 06:00:00', $end->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Damascus', $start->getTimezone()->getName());
    }

    #[Test]
    public function a_report_period_covers_whole_work_days(): void
    {
        [$start, $end] = app(WorkDay::class)->rangeBetween('2026-12-01', '2026-12-03');

        $this->assertSame('2026-12-01 06:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04 06:00:00', $end->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function the_start_comes_from_the_settings(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        app(SettingsService::class)->update(['work_day_start' => '07:30']);

        $workDay = app(WorkDay::class);

        $this->assertSame('2026-12-01', $workDay->of(CarbonImmutable::parse('2026-12-02 07:29', 'Asia/Damascus'))->toDateString());
        $this->assertSame('2026-12-02', $workDay->of(CarbonImmutable::parse('2026-12-02 07:30', 'Asia/Damascus'))->toDateString());
        $this->assertSame('2026-12-02 07:30', $workDay->rangeFor('2026-12-02')[0]->format('Y-m-d H:i'));
    }

    #[Test]
    public function a_moment_in_utc_is_read_in_damascus_time(): void
    {
        // 03:00 UTC = 06:00 in Damascus (UTC+3)
        $this->assertSame('2026-12-02', app(WorkDay::class)->of(CarbonImmutable::parse('2026-12-02 03:00', 'UTC'))->toDateString());
        $this->assertSame('2026-12-01', app(WorkDay::class)->of(CarbonImmutable::parse('2026-12-02 02:59', 'UTC'))->toDateString());
    }
}
