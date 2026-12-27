<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Provider;
use App\Models\Specialty;
use App\Services\AuditLoggerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClinicSetupController extends Controller
{
    public function index()
    {
        $specialties = Specialty::withCount('providers')
            ->orderBy('name')
            ->get();

        $providers = Provider::with('specialty')
            ->orderBy('name')
            ->get();

        return view('setup.index', compact('specialties', 'providers'));
    }

    /**
     * إضافة تخصص جديد
     */
    public function storeSpecialty(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150', 'unique:specialties,name'],
        ], [
            'name.unique' => 'هذا التخصص مسجل مسبقاً.',
        ]);

        $specialty = Specialty::create([
            'name'               => $data['name'],
            'is_booking_enabled' => true,
        ]);

        AuditLoggerService::log(
            'specialty_created',
            $specialty,
            null,
            $specialty->toArray(),
            auth()->id()
        );

        return back()->with('success', 'تم إضافة التخصص بنجاح.');
    }

    /**
     * تشغيل أو إيقاف الحجز لتخصص معين
     */
    public function toggleSpecialtyBooking(Specialty $specialty)
    {
        $oldValues = $specialty->toArray();

        $specialty->update([
            'is_booking_enabled' => !$specialty->is_booking_enabled,
        ]);

        AuditLoggerService::log(
            'specialty_booking_toggled',
            $specialty,
            $oldValues,
            $specialty->fresh()->toArray(),
            auth()->id()
        );

        $statusText = $specialty->is_booking_enabled ? 'تفعيل' : 'إيقاف';
        return back()->with('success', "تم {$statusText} الحجز لتخصص ({$specialty->name}).");
    }

    /**
     * حذف تخصص طبي (بشرط عدم ارتباطه بأي موظف/طبيب)
     */
    public function destroySpecialty(Specialty $specialty)
    {
        if ($specialty->providers()->exists()) {
            return back()->with('error', "لا يمكن حذف تخصص ({$specialty->name}) لوجود أطباء أو وحدات مرتبطة به. يرجى حذفهم أولاً.");
        }

        $oldValues = $specialty->toArray();
        $name = $specialty->name;

        AuditLoggerService::log(
            'specialty_deleted',
            $specialty,
            $oldValues,
            null,
            auth()->id()
        );

        $specialty->delete();

        return back()->with('success', "تم حذف تخصص ({$name}) بنجاح.");
    }

    /**
     * إضافة موظف (طبيب / أشعة / مخبر)
     */
    public function storeProvider(Request $request)
    {
        $data = $request->validate([
            'name'         => ['required', 'string', 'max:150'],
            'type'         => ['required', 'in:doctor,radiology,lab'],
            'specialty_id' => ['required', 'exists:specialties,id'],
            'is_recurring' => ['nullable', 'boolean'],
        ]);

        $provider = Provider::create([
            'name'         => $data['name'],
            'type'         => $data['type'],
            'specialty_id' => $data['specialty_id'],
            'is_recurring' => $request->boolean('is_recurring'),
            'is_active'    => true,
        ]);

        AuditLoggerService::log(
            'provider_created',
            $provider,
            null,
            $provider->toArray(),
            auth()->id()
        );

        return back()->with('success', 'تم إضافة الموظف وربطه بالتخصص بنجاح.');
    }

    /**
     * تبديل حالة التكرار الأسبوعي للموظف (is_recurring)
     */
    public function toggleProviderRecurring(Provider $provider)
    {
        $oldValues = $provider->toArray();

        $provider->update([
            'is_recurring' => !$provider->is_recurring,
        ]);

        AuditLoggerService::log(
            'provider_recurring_toggled',
            $provider,
            $oldValues,
            $provider->fresh()->toArray(),
            auth()->id()
        );

        return back()->with('success', "تم تحديث إعداد التكرار الأسبوعي لـ ({$provider->name}).");
    }

    /**
     * تفعيل أو تعطيل الموظف (is_active)
     */
    public function toggleProviderActive(Provider $provider)
    {
        $oldValues = $provider->toArray();

        $provider->update([
            'is_active' => !$provider->is_active,
        ]);

        AuditLoggerService::log(
            'provider_status_toggled',
            $provider,
            $oldValues,
            $provider->fresh()->toArray(),
            auth()->id()
        );

        $statusText = $provider->is_active ? 'تفعيل' : 'تعطيل';
        return back()->with('success', "تم {$statusText} حساب ({$provider->name}).");
    }

    /**
     * حذف موظف / طبيب بأمان
     */
    public function destroyProvider(Provider $provider)
    {
        $hasUpcomingAppointments = $provider->appointments()
            ->where('status', 'scheduled')
            ->whereDate('appointment_date', '>=', now()->toDateString())
            ->exists();

        if ($hasUpcomingAppointments) {
            return back()->with('error', "لا يمكن حذف ({$provider->name}) لوجود مواعيد قادمة نشطة لديه. يرجى إلغاؤها أولاً.");
        }

        if ($provider->appointments()->exists()) {
            return back()->with('error', "لا يمكن حذف ({$provider->name}) نهائياً لوجود سجل مواعيد/فواتير سابقة مرتبطة به. يمكنك إيقاف تفعيله من زر الحالة بدلاً من الحذف.");
        }

        DB::transaction(function () use ($provider) {
            $oldValues = $provider->toArray();

            AuditLoggerService::log(
                'provider_deleted',
                $provider,
                $oldValues,
                null,
                auth()->id()
            );

            $provider->timeSlots()->delete();
            if (method_exists($provider, 'schedules')) {
                $provider->schedules()->delete();
            }
            if (method_exists($provider, 'exceptions')) {
                $provider->exceptions()->delete();
            }

            $provider->delete();
        });

        return back()->with('success', "تم حذف ({$provider->name}) من النظام بنجاح.");
    }
}