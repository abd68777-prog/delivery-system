<?php

namespace Tests\Feature;

use App\Models\CancelReason;
use App\Models\Captain;
use App\Models\CaptainAbsence;
use App\Models\CaptainPayment;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\InteractsWithClerk;
use Tests\TestCase;

/**
 * The Excel export of the four reports (SRS §4.6): the same data as the JSON
 * report for the same filters, right to left, Arabic headings, whole amounts.
 */
class ReportExportTest extends TestCase
{
    use InteractsWithClerk, RefreshDatabase;

    private User $admin;

    private Captain $ahmad;

    private Captain $samer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpClerk();
        $this->seed(SettingsSeeder::class);
        $this->admin = User::factory()->admin()->linked()->create(['name' => 'المدير']);
        $this->ahmad = Captain::factory()->create(['name' => 'أحمد', 'mobile' => '0944111111']);
        $this->samer = Captain::factory()->create(['name' => 'سامر', 'mobile' => '0944222222']);
        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00', 'Asia/Damascus'));
    }

    #[Test]
    public function the_orders_file_matches_the_report_with_the_same_filters(): void
    {
        $this->delivered($this->ahmad, '2026-12-03 10:00', 150, 50);
        $this->delivered($this->ahmad, '2026-12-04 02:00', 200, 75); // work day 2026-12-03
        $this->delivered($this->samer, '2026-12-03 11:00', 300, 100);
        $this->delivered($this->samer, '2026-12-04 07:00', 999, 999); // the next work day

        $filters = ['from' => '2026-12-03', 'to' => '2026-12-03'];
        $report = $this->reportData('orders', $filters);
        $sheet = $this->sheet('orders', $filters);

        $this->assertTrue($sheet->getRightToLeft());
        $this->assertSame('تقرير الطلبات', $sheet->getTitle());
        $this->assertSame([
            ['الكابتن', 'رقم الموبايل', 'عدد الطلبات', 'مجموع الأجور', 'مجموع حصة المكتب'],
            ['أحمد', '0944111111', 2, 350, 125],
            ['سامر', '0944222222', 1, 300, 100],
            ['المجموع', null, 3, 650, 225],
        ], $this->cells($sheet));

        foreach ($report['rows'] as $i => $row) {
            $this->assertSame(
                [$row['captain']['name'], $row['orders_count'], $row['fees_total'], $row['office_share_total']],
                [$sheet->getCell('A'.($i + 2))->getValue(), $sheet->getCell('C'.($i + 2))->getValue(), $sheet->getCell('D'.($i + 2))->getValue(), $sheet->getCell('E'.($i + 2))->getValue()],
            );
        }

        $this->assertSame('#,##0', $sheet->getStyle('D2')->getNumberFormat()->getFormatCode());
        $this->assertTrue($sheet->getStyle('A4')->getFont()->getBold());

        $this->assertSame(
            [['الكابتن', 'رقم الموبايل', 'عدد الطلبات', 'مجموع الأجور', 'مجموع حصة المكتب'], ['سامر', '0944222222', 2, 1299, 1099], ['المجموع', null, 2, 1299, 1099]],
            $this->cells($this->sheet('orders', ['captain_id' => $this->samer->id])),
        );
    }

    #[Test]
    public function the_cancellations_file_counts_per_reason(): void
    {
        $customer = CancelReason::create(['text' => 'الزبون ألغى']);
        $old = CancelReason::create(['text' => 'سبب قديم', 'is_active' => false]);
        Order::factory()->cancelled()->count(2)->create(['cancel_reason_id' => $customer->id, 'created_at' => $this->at('2026-12-03 09:00')]);
        Order::factory()->cancelled()->create(['cancel_reason_id' => $old->id, 'created_at' => $this->at('2026-12-03 10:00')]);

        $this->assertSame([
            ['سبب الإلغاء', 'السبب فعّال', 'عدد الطلبات الملغاة'],
            ['الزبون ألغى', 'نعم', 2],
            ['سبب قديم', 'لا', 1],
            ['المجموع', null, 3],
        ], $this->cells($this->sheet('cancellations', ['from' => '2026-12-03', 'to' => '2026-12-03'])));
    }

    #[Test]
    public function the_absences_file_has_a_line_per_absence(): void
    {
        $staff = User::factory()->create(['name' => 'الموظف']);
        CaptainAbsence::factory()->for($this->ahmad)->create([
            'work_day' => '2026-12-03', 'note' => 'مريض', 'recorded_by' => $staff->id,
            'created_at' => $this->at('2026-12-03 07:30'), 'returned_at' => $this->at('2026-12-03 11:00'),
        ]);
        CaptainAbsence::factory()->for($this->samer)->create([
            'work_day' => '2026-12-02', 'note' => null, 'recorded_by' => $this->admin->id,
            'created_at' => $this->at('2026-12-02 08:00'),
        ]);
        CaptainAbsence::factory()->for($this->samer)->create(['work_day' => '2026-11-20', 'recorded_by' => $staff->id]);

        $this->assertSame([
            ['الكابتن', 'رقم الموبايل', 'يوم الغياب', 'الملاحظة', 'سجّله', 'وقت التسجيل', 'وقت العودة'],
            ['أحمد', '0944111111', '2026-12-03', 'مريض', 'الموظف', '2026-12-03 07:30', '2026-12-03 11:00'],
            ['سامر', '0944222222', '2026-12-02', null, 'المدير', '2026-12-02 08:00'],
            ['المجموع', null, 2],
        ], $this->cells($this->sheet('absences', ['from' => '2026-12-01', 'to' => '2026-12-04'])));

        $this->assertSame(['الكابتن', 'أحمد', 'المجموع'], array_column($this->cells($this->sheet('absences', ['captain_id' => $this->ahmad->id])), 0));
    }

    #[Test]
    public function text_typed_by_users_is_written_as_text_never_as_a_formula(): void
    {
        // A note or a name (the Clerk name is the user's own) that looks like a formula.
        $staff = User::factory()->create(['name' => '@SUM(1+1)']);
        $formula = '=HYPERLINK("http://example.com","اضغط هنا")';
        CaptainAbsence::factory()->for($this->ahmad)->create([
            'work_day' => '2026-12-03', 'note' => $formula, 'recorded_by' => $staff->id,
            'created_at' => $this->at('2026-12-03 07:30'),
        ]);

        $sheet = $this->sheet('absences', ['from' => '2026-12-03', 'to' => '2026-12-03']);

        foreach (['D2' => $formula, 'E2' => '@SUM(1+1)', 'B2' => '0944111111'] as $cell => $text) {
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell($cell)->getDataType(), $cell);
            $this->assertSame($text, $sheet->getCell($cell)->getValue());
        }

        // Numbers stay numbers.
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C3')->getDataType());
    }

    #[Test]
    public function a_cancelled_payment_is_struck_through_and_left_out_of_the_total(): void
    {
        $paid = CaptainPayment::factory()->for($this->ahmad)->create([
            'amount' => 500, 'received_by' => $this->admin->id, 'note' => 'دفعة الأسبوع', 'created_at' => $this->at('2026-12-03 10:00'),
        ]);
        $cancelled = CaptainPayment::factory()->for($this->ahmad)->cancelled($this->admin)->create([
            'amount' => 300, 'received_by' => $this->admin->id, 'created_at' => $this->at('2026-12-03 12:00'), 'cancelled_at' => $this->at('2026-12-03 12:05'),
        ]);
        Order::factory()->delivered($this->ahmad)->create(['locked_by_payment_id' => $paid->id]);

        $sheet = $this->sheet('payments', ['from' => '2026-12-03', 'to' => '2026-12-03']);

        $this->assertSame([
            ['رقم الدفعة', 'الكابتن', 'المبلغ', 'استلمها', 'الملاحظة', 'وقت القبض', 'الطلبات المقفلة', 'الحالة', 'سبب الإلغاء', 'ألغاها', 'وقت الإلغاء'],
            [$cancelled->id, 'أحمد', 300, 'المدير', null, '2026-12-03 12:00', 0, 'ملغاة', 'wrong amount', 'المدير', '2026-12-03 12:05'],
            [$paid->id, 'أحمد', 500, 'المدير', 'دفعة الأسبوع', '2026-12-03 10:00', 1, 'مقبوضة'],
            ['مجموع الدفعات غير الملغاة', null, 500],
        ], $this->cells($sheet));

        $this->assertTrue($sheet->getStyle('A2')->getFont()->getStrikethrough());
        $this->assertFalse($sheet->getStyle('A3')->getFont()->getStrikethrough());
        $this->assertSame($this->reportData('payments', ['from' => '2026-12-03', 'to' => '2026-12-03'])['total_active'], $sheet->getCell('C4')->getValue());
    }

    #[Test]
    public function an_empty_report_is_a_sheet_with_headings_and_a_zero_total(): void
    {
        $this->assertSame(
            [['سبب الإلغاء', 'السبب فعّال', 'عدد الطلبات الملغاة'], ['المجموع', null, 0]],
            $this->cells($this->sheet('cancellations', [])),
        );
    }

    #[Test]
    public function the_file_is_named_after_the_report_and_period(): void
    {
        $this->download('orders', ['from' => '2026-12-01', 'to' => '2026-12-31'])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->assertDownload('report-orders-2026-12-01-2026-12-31.xlsx');

        $this->download('payments', [])->assertDownload('report-payments-start-now.xlsx');
    }

    #[Test]
    public function only_the_admin_exports_and_only_the_four_reports(): void
    {
        $staff = User::factory()->linked()->create();

        $this->actingAsClerkUser($staff)
            ->getJson('/api/v1/reports/orders/export')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        $this->actingAsClerkUser($this->admin)->getJson('/api/v1/reports/users/export')->assertNotFound();

        $this->actingAsClerkUser($this->admin)
            ->getJson('/api/v1/reports/orders/export?from=2026-12-04&to=2026-12-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to'], 'errors');
    }

    #[Test]
    public function exporting_needs_a_token(): void
    {
        $this->getJson('/api/v1/reports/orders/export')->assertUnauthorized();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return TestResponse<Response>
     */
    private function download(string $type, array $query): TestResponse
    {
        return $this->actingAsClerkUser($this->admin)
            ->get("/api/v1/reports/{$type}/export?".http_build_query($query));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function sheet(string $type, array $query): Worksheet
    {
        $response = $this->download($type, $query)->assertOk()->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $response);

        return IOFactory::load($response->getFile()->getPathname())->getActiveSheet();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function reportData(string $type, array $query): array
    {
        return $this->actingAsClerkUser($this->admin)
            ->getJson("/api/v1/reports/{$type}?".http_build_query($query))
            ->assertOk()
            ->json('data');
    }

    /**
     * The used cells, row by row, without trailing empty cells.
     *
     * @return list<list<mixed>>
     */
    private function cells(Worksheet $sheet): array
    {
        $rows = [];

        foreach ($sheet->toArray(null, false, false) as $row) {
            while ($row !== [] && end($row) === null) {
                array_pop($row);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    private function delivered(Captain $captain, string $createdAt, int $fee, int $share): Order
    {
        return Order::factory()->delivered($captain)->create(['created_at' => $this->at($createdAt), 'fee' => $fee, 'office_share' => $share]);
    }

    private function at(string $moment): Carbon
    {
        return Carbon::parse($moment, 'Asia/Damascus');
    }
}
