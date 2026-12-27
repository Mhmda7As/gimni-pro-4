<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Provider;
use App\Models\Specialty;
use Carbon\Carbon;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    public function index(Request $request)
    {
        $month = $request->input('month', now()->month);
        $year = $request->input('year', now()->year);

        $query = $this->buildFinanceQuery($request, $month, $year);

        $stats = (clone $query)
            ->selectRaw('COALESCE(SUM(payment_amount), 0) as total_revenue, SUM(CASE WHEN payment_amount > 0 THEN 1 ELSE 0 END) as paid_visits, COUNT(*) as total_visits')
            ->first();

        $totalRevenue = (float) ($stats->total_revenue ?? 0);
        $paidVisitsCount = (int) ($stats->paid_visits ?? 0);
        $totalVisitsCount = (int) ($stats->total_visits ?? 0);

        $appointments = $query->with(['patient', 'provider.specialty'])
            ->orderByDesc('appointment_date')
            ->orderByDesc('start_time')
            ->paginate(25)
            ->withQueryString();

        // تعمية بيانات المرضى في السيرفر قبل إرسالها للواجهة
        $appointments->getCollection()->transform(function ($apt) {
            $apt->masked_patient_name = $this->maskName($apt->patient->last_registered_name ?? '');
            $apt->masked_patient_phone = $this->maskPhone($apt->patient->phone_number ?? '');
            return $apt;
        });

        $specialties = Specialty::orderBy('name')->get();
        $providers = Provider::orderBy('name')->get();

        return view('finance.index', compact(
            'appointments',
            'specialties',
            'providers',
            'totalRevenue',
            'paidVisitsCount',
            'totalVisitsCount',
            'month',
            'year'
        ));
    }

    /**
     * تصدير التقرير المالي إلى Excel (مع الحفاظ على تعمية بيانات المرضى)
     */
    public function export(Request $request)
    {
        $month = $request->input('month', now()->month);
        $year = $request->input('year', now()->year);

        $query = $this->buildFinanceQuery($request, $month, $year)
            ->with(['patient', 'provider.specialty'])
            ->orderByDesc('appointment_date')
            ->orderByDesc('start_time');

        $fileName = "finance_report_{$year}_{$month}.csv";

        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        $callback = function () use ($query) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'رقم الموعد',
                'التاريخ',
                'المريض (معمّى)',
                'الهاتف (معمّى)',
                'التخصص',
                'الطبيب / القسم',
                'حالة الزيارة',
                'المبلغ المدفوع',
            ]);

            $query->chunk(200, function ($appointments) use ($file) {
                foreach ($appointments as $apt) {
                    fputcsv($file, [
                        $apt->id,
                        Carbon::parse($apt->appointment_date)->format('Y-m-d'),
                        $this->sanitizeCsvCell($this->maskName($apt->patient->last_registered_name ?? '')),
                        $this->sanitizeCsvCell($this->maskPhone($apt->patient->phone_number ?? '')),
                        $this->sanitizeCsvCell($apt->provider->specialty->name ?? ''),
                        $this->sanitizeCsvCell($apt->provider->name ?? ''),
                        $apt->status === 'attended' ? 'حضر' : $apt->status,
                        number_format((float) $apt->payment_amount, 2, '.', ''),
                    ]);
                }
            });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    private function buildFinanceQuery(Request $request, $month, $year)
    {
        $query = Appointment::query()
            ->where('status', '!=', 'cancelled');

        if ($year && $year !== 'all') {
            $y = (int) $year;
            if ($month && $month !== 'all') {
                $m = max(1, min(12, (int) $month));
                $start = Carbon::create($y, $m, 1)->startOfMonth()->toDateString();
                $end = Carbon::create($y, $m, 1)->endOfMonth()->toDateString() . ' 23:59:59';
                $query->whereBetween('appointment_date', [$start, $end]);
            } else {
                $query->whereBetween('appointment_date', ["{$y}-01-01", "{$y}-12-31 23:59:59"]);
            }
        } elseif ($month && $month !== 'all') {
            $query->whereMonth('appointment_date', (int) $month);
        }

        if ($specialtyId = $request->input('specialty_id')) {
            $query->whereHas('provider', fn($q) => $q->where('specialty_id', $specialtyId));
        }

        if ($providerId = $request->input('provider_id')) {
            $query->where('provider_id', $providerId);
        }

        return $query->orderByDesc('appointment_date')->orderByDesc('start_time');
    }

    /**
     * تعمية الاسم في السيرفر: إظهار أول حرفين فقط
     */
    private function maskName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '***';
        }
        return mb_substr($name, 0, 2, 'UTF-8') . '***';
    }

    /**
     * تعمية الهاتف في السيرفر: إظهار آخر 4 أرقام فقط
     */
    private function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) < 4) {
            return '******';
        }
        return '******' . substr($digits, -4);
    }

    private function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }
}