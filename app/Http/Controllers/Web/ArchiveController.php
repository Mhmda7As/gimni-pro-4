<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Provider;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ArchiveController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->buildArchiveQuery($request);

        $totalAmount = (clone $query)->sum('payment_amount');
        $appointments = $query->with(['patient', 'provider.specialty'])
            ->orderByDesc('appointment_date')
            ->orderByDesc('start_time')
            ->paginate(25)
            ->withQueryString();
        $providers = Provider::with('specialty')->orderBy('name')->get();

        return view('archive.index', compact('appointments', 'providers', 'totalAmount'));
    }

    public function export(Request $request)
    {
        $query = $this->buildArchiveQuery($request)
            ->with(['patient', 'provider.specialty'])
            ->orderByDesc('appointment_date')
            ->orderByDesc('start_time');

        $fileName = 'archive_appointments_' . now()->format('Y-m-d_H-i') . '.csv';

        $headers = [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Pragma'              => 'no-cache',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Expires'             => '0',
        ];

        $statusLabels = [
            'scheduled' => 'محجوز (منتهي)',
            'attended'  => 'حضر',
            'cancelled' => 'ملغي',
            'no_show'   => 'لم يحضر',
        ];

        $callback = function () use ($query, $statusLabels) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");

            fputcsv($file, [
                'رقم الموعد',
                'التاريخ',
                'الوقت',
                'اسم المريض',
                'رقم الهاتف',
                'الطبيب / القسم',
                'التخصص',
                'الحالة',
                'المبلغ المدفوع',
                'ملاحظات',
            ]);

            $query->chunk(200, function ($appointments) use ($file, $statusLabels) {
                foreach ($appointments as $apt) {
                    fputcsv($file, [
                        $apt->id,
                        Carbon::parse($apt->appointment_date)->format('Y-m-d'),
                        Carbon::parse($apt->start_time)->format('H:i'),
                        $this->sanitizeCsvCell($apt->patient->last_registered_name ?? 'غير محدد'),
                        $this->sanitizeCsvCell($apt->patient->phone_number ?? ''),
                        $this->sanitizeCsvCell($apt->provider->name ?? 'غير محدد'),
                        $this->sanitizeCsvCell($apt->provider->specialty->name ?? ''),
                        $statusLabels[$apt->status] ?? $apt->status,
                        number_format((float) $apt->payment_amount, 2, '.', ''),
                        $this->sanitizeCsvCell($apt->notes ?? ''),
                    ]);
                }
            });

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    private function buildArchiveQuery(Request $request)
    {
        $today = Carbon::today()->toDateString();

        $query = Appointment::query()
            ->where(function ($q) use ($today) {
                $q->where('appointment_date', '<', $today)
                  ->orWhere('is_archived', true);
            });

        if ($search = trim((string) $request->input('search'))) {
            $query->whereHas('patient', function ($q) use ($search) {
                $q->where('last_registered_name', 'like', "%{$search}%")
                  ->orWhere('phone_number', 'like', "%{$search}%");
            });
        }

        if ($providerId = $request->input('provider_id')) {
            $query->where('provider_id', $providerId);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($dateFrom = $request->input('date_from')) {
            $query->where('appointment_date', '>=', $dateFrom);
        }

        if ($dateTo = $request->input('date_to')) {
            $query->where('appointment_date', '<=', $dateTo . ' 23:59:59');
        }

        return $query;
    }

    private function sanitizeCsvCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $value;
        }
        return $value;
    }
}