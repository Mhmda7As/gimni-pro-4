@extends('layouts.app')

@section('title', 'اليومية - مواعيد اليوم')
@section('header', 'اليومية (مواعيد اليوم فقط)')

@section('content')
<div x-data="dailyDesk(@js($appointments), @js($specialties), @js($providers), @js($availableSlots))" class="space-y-6">

    <!-- بطاقات الإحصاء الفورية لليوم -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white p-4 rounded-xl border border-slate-200 flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-500 font-semibold">إجمالي مواعيد اليوم</p>
                <p class="text-2xl font-bold text-slate-800 mt-1" x-text="items.length"></p>
            </div>
            <div class="w-10 h-10 rounded-lg bg-teal-50 text-teal-700 flex items-center justify-center">
                <i data-lucide="calendar" class="w-5 h-5"></i>
            </div>
        </div>

        <div class="bg-white p-4 rounded-xl border border-slate-200 flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-500 font-semibold">الحالات الحاضرة</p>
                <p class="text-2xl font-bold text-emerald-600 mt-1" x-text="items.filter(i => i.status === 'attended').length"></p>
            </div>
            <div class="w-10 h-10 rounded-lg bg-emerald-50 text-emerald-600 flex items-center justify-center">
                <i data-lucide="user-check" class="w-5 h-5"></i>
            </div>
        </div>

        <div class="bg-white p-4 rounded-xl border border-slate-200 flex items-center justify-between">
            <div>
                <p class="text-xs text-slate-500 font-semibold">تحصيلات اليوم</p>
                <p class="text-2xl font-bold text-amber-600 mt-1" x-text="totalRevenue.toFixed(2)"></p>
            </div>
            <div class="w-10 h-10 rounded-lg bg-amber-50 text-amber-600 flex items-center justify-center">
                <i data-lucide="coins" class="w-5 h-5"></i>
            </div>
        </div>
    </div>

    <!-- شريط الأدوات: البحث + الفلترة + حجز يدوي سريع -->
    <div class="bg-white p-4 rounded-xl border border-slate-200 flex flex-col lg:flex-row gap-3 items-stretch lg:items-center justify-between">
        <div class="flex flex-col sm:flex-row gap-3 flex-1">
            <div class="relative flex-1 max-w-md">
                <input type="text" x-model="search" placeholder="بحث باسم المريض أو رقم الهاتف..."
                       class="w-full pl-4 pr-10 py-2 rounded-lg border border-slate-300 text-sm focus:ring-2 focus:ring-teal-600 outline-none">
                <i data-lucide="search" class="w-4 h-4 text-slate-400 absolute right-3 top-2.5"></i>
            </div>

            <select x-model="selectedProvider"
                    class="px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white focus:ring-2 focus:ring-teal-600 outline-none">
                <option value="">جميع الأطباء والأقسام</option>
                @foreach($providers as $provider)
                    <option value="{{ $provider->id }}">{{ $provider->name }} ({{ $provider->specialty->name ?? '' }})</option>
                @endforeach
            </select>

            <select x-model="selectedConsentFilter"
                    class="px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white focus:ring-2 focus:ring-teal-600 outline-none">
                <option value="">كل حالات KVKK</option>
                <option value="verified_digital">رقمي — واتساب</option>
                <option value="verified_paper">ورقي — موثق</option>
                <option value="pending_checkin">هاتف — بانتظار الاستكمال</option>
            </select>
        </div>

        <button @click="showQuickModal = true"
                class="bg-teal-700 hover:bg-teal-800 text-white font-bold px-4 py-2 rounded-lg text-sm flex items-center justify-center gap-2 transition cursor-pointer">
            <i data-lucide="plus-circle" class="w-4 h-4"></i>
            <span>حجز يدوي سريع</span>
        </button>
    </div>

    <!-- إشعار فوري للعمليات (Toast) -->
    <div x-show="toastMessage" x-cloak x-transition
         :class="toastError ? 'bg-red-600' : 'bg-slate-800'"
         class="fixed bottom-5 left-5 text-white px-4 py-3 rounded-xl shadow-lg text-sm z-50 flex items-center gap-2">
        <span x-text="toastMessage"></span>
    </div>

    <!-- جدول مواعيد اليوم -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden shadow-sm">
        <div class="overflow-x-auto">
            <table class="w-full text-right border-collapse">
                <thead>
                    <tr class="bg-slate-50 border-b border-slate-200 text-xs font-bold text-slate-600">
                        <th class="py-3.5 px-4">الوقت</th>
                        <th class="py-3.5 px-4">المريض</th>
                        <th class="py-3.5 px-4">الطبيب / القسم</th>
                        <th class="py-3.5 px-4">الحالة &amp; KVKK</th>
                        <th class="py-3.5 px-4">الدفعة</th>
                        <th class="py-3.5 px-4">إجراءات سريعة</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 text-sm">
                    <template x-for="item in filteredItems" :key="item.id">
                        <tr class="hover:bg-slate-50/80 transition">
                            <td class="py-3 px-4 font-bold text-slate-800 whitespace-nowrap" x-text="item.time"></td>

                            <td class="py-3 px-4">
                                <div class="font-semibold text-slate-800 flex items-center gap-2">
                                    <span x-text="item.patient_name"></span>
                                    <span x-show="item.is_banned" class="px-2 py-0.5 text-[11px] rounded-full bg-red-100 text-red-700 font-bold">
                                        محظور
                                    </span>
                                </div>
                                <div class="text-xs text-slate-500 mt-0.5" dir="ltr" x-text="item.patient_phone"></div>
                                <div x-show="item.staff_comment" class="text-[11px] text-slate-500 mt-0.5" x-text="item.staff_comment"></div>
                                <div x-show="item.no_show_count > 0" class="text-[11px] text-amber-600 mt-0.5">
                                    مرات الغياب: <span x-text="item.no_show_count"></span>
                                </div>
                            </td>

                            <td class="py-3 px-4">
                                <div class="font-medium text-slate-800" x-text="item.provider_name"></div>
                                <div class="text-xs text-slate-500" x-text="item.specialty_name"></div>
                            </td>

                            <td class="py-3 px-4 space-y-1">
                                <div>
                                    <span class="px-2.5 py-1 rounded-full text-xs font-bold"
                                          :class="{
                                              'bg-blue-100 text-blue-700': item.status === 'scheduled',
                                              'bg-emerald-100 text-emerald-700': item.status === 'attended',
                                              'bg-amber-100 text-amber-700': item.status === 'no_show'
                                          }"
                                          x-text="statusLabel(item.status)">
                                    </span>
                                </div>

                                <div>
                                    <span class="inline-block px-2 py-0.5 rounded text-[11px] font-semibold"
                                          :class="{
                                              'bg-teal-50 text-teal-800': item.consent_state === 'verified_digital',
                                              'bg-indigo-50 text-indigo-800': item.consent_state === 'verified_paper',
                                              'bg-amber-100 text-amber-900': item.consent_state === 'pending_checkin'
                                          }"
                                          x-text="consentLabel(item)">
                                    </span>
                                </div>

                                <div x-show="item.wa_notify_status === 'failed'" class="space-y-1 pt-1">
                                    <span class="inline-block px-2 py-0.5 rounded bg-red-100 text-red-800 text-[11px] font-bold">
                                        لم يُسلَّم / فشل إرسال واتساب
                                    </span>
                                    <div class="flex flex-wrap gap-1">
                                        <button x-show="item.has_real_phone" @click="resendWa(item)"
                                                class="px-2 py-0.5 rounded bg-slate-800 hover:bg-slate-900 text-white text-[11px] font-semibold cursor-pointer">
                                            إعادة إرسال يدوي
                                        </button>
                                        <button @click="markPhoneNotified(item)"
                                                class="px-2 py-0.5 rounded bg-emerald-700 hover:bg-emerald-800 text-white text-[11px] font-semibold cursor-pointer">
                                            تم التنبيه هاتفياً
                                        </button>
                                    </div>
                                </div>
                            </td>

                            <td class="py-3 px-4 whitespace-nowrap">
                                <div class="flex items-center gap-1.5">
                                    <input type="number" step="0.01" min="0" x-model.number="item.payment_amount"
                                           @keydown.enter="savePayment(item)"
                                           class="w-24 px-2.5 py-1 rounded border border-slate-300 text-sm focus:ring-2 focus:ring-teal-600 outline-none">
                                    <button @click="savePayment(item)" title="حفظ الدفعة"
                                            class="p-1.5 rounded bg-slate-100 hover:bg-teal-600 hover:text-white text-slate-600 transition cursor-pointer">
                                        <i data-lucide="check" class="w-4 h-4"></i>
                                    </button>
                                </div>
                            </td>

                            <td class="py-3 px-4 whitespace-nowrap">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <button x-show="item.consent_state === 'pending_checkin' || !item.id_verified_at"
                                            @click="openCheckInModal(item)"
                                            class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-indigo-600 hover:bg-indigo-700 text-white transition cursor-pointer">
                                        استكمال الهوية / KVKK
                                    </button>

                                    <a :href="`${appointmentsBaseUrl}/${item.id}/kvkk-print`" target="_blank"
                                       class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-slate-100 hover:bg-slate-200 text-slate-700 transition">
                                        نموذج KVKK
                                    </a>

                                    <button @click="changeStatus(item, 'attended')"
                                            :disabled="item.status === 'attended'"
                                            class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-emerald-600 hover:bg-emerald-700 disabled:opacity-40 text-white transition cursor-pointer">
                                        حضور
                                    </button>

                                    <button @click="changeStatus(item, 'no_show')"
                                            :disabled="item.status === 'no_show'"
                                            class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-amber-500 hover:bg-amber-600 disabled:opacity-40 text-white transition cursor-pointer">
                                        غياب
                                    </button>

                                    <button @click="openCancelModal(item)"
                                            class="px-2.5 py-1.5 rounded-lg text-xs font-bold bg-red-600 hover:bg-red-700 text-white transition cursor-pointer">
                                        إلغاء
                                    </button>

                                    <button @click="openBanModal(item)"
                                            :class="item.is_banned ? 'bg-slate-700 text-white' : 'bg-slate-100 text-slate-700 hover:bg-slate-200'"
                                            class="px-2.5 py-1.5 rounded-lg text-xs font-bold transition cursor-pointer"
                                            x-text="item.is_banned ? 'فك الحظر' : 'حظر'">
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </template>

                    <tr x-show="filteredItems.length === 0">
                        <td colspan="6" class="py-8 text-center text-slate-500">
                            لا توجد مواعيد مطابقة لبحثك اليوم.
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <!-- نافذة الحجز اليدوي السريع (حضوري / هاتفي) -->
    <div x-show="showQuickModal" x-cloak class="fixed inset-0 bg-slate-900/50 flex items-center justify-center p-4 z-50">
        <div @click.away="showQuickModal = false" class="bg-white rounded-2xl max-w-lg w-full p-6 shadow-xl max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between pb-3 border-b border-slate-100">
                <h3 class="font-bold text-lg text-slate-800">إضافة حجز يدوي</h3>
                <button @click="showQuickModal = false" class="text-slate-400 hover:text-slate-600">✕</button>
            </div>

            <form method="POST" action="{{ route('desk.quick-book') }}" class="mt-4 space-y-4">
                @csrf

                <div class="grid grid-cols-2 gap-2">
                    <label class="flex items-center gap-2 p-2.5 rounded-lg border cursor-pointer"
                           :class="quickForm.booking_source === 'desk_in_person' ? 'border-teal-600 bg-teal-50 text-teal-900' : 'border-slate-200'">
                        <input type="radio" name="booking_source" value="desk_in_person" x-model="quickForm.booking_source">
                        <span class="text-xs font-bold">حضوري بالاستقبال</span>
                    </label>
                    <label class="flex items-center gap-2 p-2.5 rounded-lg border cursor-pointer"
                           :class="quickForm.booking_source === 'phone' ? 'border-amber-600 bg-amber-50 text-amber-900' : 'border-slate-200'">
                        <input type="radio" name="booking_source" value="phone" x-model="quickForm.booking_source">
                        <span class="text-xs font-bold">اتصال هاتفي</span>
                    </label>
                </div>

                <div x-show="quickForm.booking_source === 'phone'"
                     class="p-3 rounded-lg bg-amber-50 border border-amber-200 text-xs text-amber-900 leading-relaxed">
                    تنبيه: حجز هاتفي بدون موافقة KVKK. يُرجى استكمال الهوية والموافقة عند حضور المريض. إذا لم تُستكمل الموافقة قبل نهاية يوم الموعد (23:55)، يُحذف الموعد تلقائياً وتُحرَّر الخانة دون إرسال رسالة إلغاء.
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">التخصص</label>
                        <select x-model="quickForm.specialty_id" @change="quickForm.provider_id=''; quickForm.date='';"
                                class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                            <option value="">-- اختر التخصص --</option>
                            <template x-for="spec in specialties" :key="spec.id">
                                <option :value="spec.id" x-text="spec.name"></option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">الطبيب</label>
                        <select x-model="quickForm.provider_id" @change="quickForm.date='';"
                                class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                            <option value="">-- اختر الطبيب --</option>
                            <template x-for="prov in filteredProviders" :key="prov.id">
                                <option :value="prov.id" x-text="prov.name"></option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">التاريخ</label>
                        <select x-model="quickForm.date"
                                class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                            <option value="">-- اختر التاريخ --</option>
                            <template x-for="d in availableDates" :key="d">
                                <option :value="d" x-text="d"></option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-bold text-slate-700 mb-1">الفترة المتاحة</label>
                        <select name="time_slot_id" required class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm bg-white">
                            <option value="">-- اختر الوقت --</option>
                            <template x-for="slot in filteredQuickSlots" :key="slot.id">
                                <option :value="slot.id" x-text="`${slot.date} | ${slot.time} — ${slot.provider_name}`"></option>
                            </template>
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1"
                           x-text="quickForm.booking_source === 'phone' ? 'اسم مبدئي — يُطابَق مع الهوية عند الحضور' : 'الاسم الكامل (حسب الهوية/الجواز — أحرف إنجليزية أو تركية، مثال: Ahmet Yılmaz)'"></label>
                    <input type="text" name="name" required class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm">
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">
                        رقم الهاتف (مع رمز الدولة)
                        <span x-show="quickForm.booking_source === 'desk_in_person'" class="text-slate-400 font-normal">(اختياري للحضور بدون واتساب)</span>
                    </label>
                    <input type="text" name="phone" :required="quickForm.booking_source === 'phone'" placeholder="905XXXXXXXXX" dir="ltr"
                           class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm text-right">
                </div>

                <div x-show="quickForm.booking_source === 'desk_in_person'" class="space-y-2">
                    <label class="block text-xs font-bold text-slate-700">توثيق موافقة KVKK</label>
                    <div class="grid grid-cols-2 gap-2">
                        <label class="flex items-center gap-2 p-2 rounded border border-slate-200 text-xs cursor-pointer">
                            <input type="radio" name="consent_mode" value="desk_paper" x-model="quickForm.consent_mode">
                            <span>توقيع ورقي (KVKK)</span>
                        </label>
                        <label class="flex items-center gap-2 p-2 rounded border border-slate-200 text-xs cursor-pointer">
                            <input type="radio" name="consent_mode" value="whatsapp_digital" x-model="quickForm.consent_mode">
                            <span>موافقة رقمية مسبقة</span>
                        </label>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-bold text-slate-700 mb-1">ملاحظة مختصرة (اختياري)</label>
                    <input type="text" name="staff_comment" maxlength="255" class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm">
                </div>

                <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                    <input type="checkbox" name="send_whatsapp" value="1" checked class="rounded text-teal-600">
                    <span>إرسال إشعار الموعد عبر واتساب</span>
                </label>

                <div class="flex justify-end gap-2 pt-3">
                    <button type="button" @click="showQuickModal = false"
                            class="px-4 py-2 rounded-lg border border-slate-300 text-sm text-slate-600">إلغاء</button>
                    <button type="submit"
                            class="px-4 py-2 rounded-lg bg-teal-700 hover:bg-teal-800 text-white font-bold text-sm">تأكيد الحجز</button>
                </div>
            </form>
        </div>
    </div>

    <!-- نافذة استكمال الهوية / KVKK -->
    <div x-show="checkInModal.open" x-cloak class="fixed inset-0 bg-slate-900/50 flex items-center justify-center p-4 z-50">
        <div @click.away="checkInModal.open = false" class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl space-y-4">
            <h3 class="font-bold text-lg text-slate-800">استكمال الهوية وموافقة KVKK</h3>
            <p class="text-xs text-slate-500" x-text="`الموعد #${checkInModal.item?.id} — ${checkInModal.item?.patient_name}`"></p>

            <div>
                <label class="block text-xs font-bold text-slate-700 mb-1">الاسم الكامل المطابق للهوية (للتوثيق الورقي)</label>
                <input type="text" x-model="checkInModal.name" placeholder="Ahmet Yılmaz"
                       class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm">
            </div>

            <div class="flex flex-col gap-2 pt-2">
                <button @click="submitCheckIn('complete_paper')"
                        class="w-full py-2 rounded-lg bg-indigo-600 hover:bg-indigo-700 text-white font-bold text-xs cursor-pointer">
                    اعتماد التوقيع الورقي (KVKK)
                </button>
                <button @click="submitCheckIn('verify_digital')"
                        class="w-full py-2 rounded-lg bg-teal-700 hover:bg-teal-800 text-white font-bold text-xs cursor-pointer">
                    ربط بموافقة رقمية فعالة + توثيق الهوية
                </button>
                <button @click="submitCheckIn('decline_kvkk')"
                        class="w-full py-2 rounded-lg bg-red-600 hover:bg-red-700 text-white font-bold text-xs cursor-pointer">
                    رفض المريض الموافقة (إلغاء وتحرير الخانة دون حفظ البيانات)
                </button>
                <button @click="checkInModal.open = false"
                        class="w-full py-2 rounded-lg border border-slate-300 text-slate-600 text-xs cursor-pointer">
                    إغلاق
                </button>
            </div>
        </div>
    </div>

    <!-- نافذة إلغاء الموعد مع السبب -->
    <div x-show="cancelModal.open" x-cloak class="fixed inset-0 bg-slate-900/50 flex items-center justify-center p-4 z-50">
        <div @click.away="cancelModal.open = false" class="bg-white rounded-2xl max-w-md w-full p-6 shadow-xl">
            <h3 class="font-bold text-lg text-slate-800">إلغاء الموعد وإرسال اعتذار</h3>
            <p class="text-sm text-slate-600 mt-1" x-text="cancelModal.item?.patient_name"></p>

            <div class="mt-4">
                <label class="block text-xs font-bold text-slate-700 mb-1">سبب الإلغاء (مطلوب)</label>
                <input type="text" x-model="cancelModal.reason" maxlength="250" required placeholder="مثال: اعتذار الطبيب لظرف طارئ"
                       class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm">
            </div>

            <div class="flex justify-end gap-2 mt-6">
                <button @click="cancelModal.open = false" class="px-4 py-2 rounded-lg border border-slate-300 text-sm">تراجع</button>
                <button @click="submitCancel()" class="px-4 py-2 rounded-lg bg-red-600 hover:bg-red-700 text-white font-bold text-sm cursor-pointer">
                    تأكيد الإلغاء
                </button>
            </div>
        </div>
    </div>

    <!-- نافذة حظر / فك حظر المريض -->
    <div x-show="banModal.open" x-cloak class="fixed inset-0 bg-slate-900/50 flex items-center justify-center p-4 z-50">
        <div @click.away="banModal.open = false" class="bg-white rounded-2xl max-w-sm w-full p-6 shadow-xl">
            <h3 class="font-bold text-lg text-slate-800" x-text="banModal.item?.is_banned ? 'فك الحظر عن المريض' : 'حظر المريض'"></h3>
            <p class="text-sm text-slate-600 mt-1" x-text="banModal.item?.patient_name"></p>

            <div x-show="!banModal.item?.is_banned" class="mt-4">
                <label class="block text-xs font-bold text-slate-700 mb-1">مدة الحظر (بالأيام)</label>
                <input type="number" x-model.number="banModal.days" min="1" max="365"
                       class="w-full px-3 py-2 rounded-lg border border-slate-300 text-sm">
            </div>

            <div class="flex justify-end gap-2 mt-6">
                <button @click="banModal.open = false" class="px-4 py-2 rounded-lg border border-slate-300 text-sm">إلغاء</button>
                <button @click="submitBan()"
                        :class="banModal.item?.is_banned ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-red-600 hover:bg-red-700'"
                        class="px-4 py-2 rounded-lg text-white font-bold text-sm"
                        x-text="banModal.item?.is_banned ? 'تأكيد فك الحظر' : 'تأكيد الحظر'">
                </button>
            </div>
        </div>
    </div>

</div>
@endsection

@push('scripts')
<script>
function dailyDesk(initialAppointments, specialties, providers, availableSlots) {
    const appointmentsBaseUrl = "{{ url('/daily-desk/appointments') }}";
    const patientsBaseUrl = "{{ url('/daily-desk/patients') }}";

    return {
        items: initialAppointments,
        specialties: specialties,
        providers: providers,
        slots: availableSlots,
        search: '',
        selectedProvider: '',
        selectedConsentFilter: '',
        showQuickModal: false,
        toastMessage: '',
        toastError: false,
        quickForm: {
            booking_source: 'desk_in_person',
            consent_mode: 'desk_paper',
            specialty_id: '',
            provider_id: '',
            date: ''
        },
        banModal: { open: false, item: null, days: 30 },
        cancelModal: { open: false, item: null, reason: '' },
        checkInModal: { open: false, item: null, name: '' },

        get filteredProviders() {
            if (!this.quickForm.specialty_id) return this.providers;
            return this.providers.filter(p => String(p.specialty_id) === String(this.quickForm.specialty_id));
        },

        get availableDates() {
            const matching = this.slots.filter(s => {
                if (this.quickForm.specialty_id && String(s.specialty_id) !== String(this.quickForm.specialty_id)) return false;
                if (this.quickForm.provider_id && String(s.provider_id) !== String(this.quickForm.provider_id)) return false;
                return true;
            });
            return [...new Set(matching.map(s => s.date))];
        },

        get filteredQuickSlots() {
            return this.slots.filter(s => {
                if (this.quickForm.specialty_id && String(s.specialty_id) !== String(this.quickForm.specialty_id)) return false;
                if (this.quickForm.provider_id && String(s.provider_id) !== String(this.quickForm.provider_id)) return false;
                if (this.quickForm.date && s.date !== this.quickForm.date) return false;
                return true;
            });
        },

        get filteredItems() {
            return this.items.filter(item => {
                const matchesProvider = !this.selectedProvider || String(item.provider_id) === String(this.selectedProvider);
                const matchesConsent = !this.selectedConsentFilter || item.consent_state === this.selectedConsentFilter;
                const q = this.search.trim().toLowerCase();
                const matchesSearch = !q || item.patient_name.toLowerCase().includes(q) || item.patient_phone.includes(q);
                return matchesProvider && matchesConsent && matchesSearch;
            });
        },

        get totalRevenue() {
            return this.items.reduce((sum, i) => sum + (parseFloat(i.payment_amount) || 0), 0);
        },

        statusLabel(status) {
            return { scheduled: 'محجوز', attended: 'حضر', cancelled: 'ملغي', no_show: 'لم يحضر' }[status] || status;
        },

        consentLabel(item) {
            if (item.consent_state === 'verified_digital') return 'رقمي — واتساب';
            if (item.consent_state === 'verified_paper') return item.paper_ref ? `ورقي (${item.paper_ref})` : 'ورقي — موثق';
            if (item.consent_state === 'pending_checkin') return 'هاتف — بانتظار الاستكمال';
            return item.consent_state;
        },

        notify(msg, isError = false) {
            this.toastMessage = msg;
            this.toastError = isError;
            setTimeout(() => { this.toastMessage = ''; }, 4000);
        },

        async parseJsonResponse(res) {
            const text = await res.text();
            try { return JSON.parse(text); }
            catch { throw new Error('استجابة غير متوقعة من الخادم (كود ' + res.status + ')'); }
        },

        async changeStatus(item, newStatus, cancelReason = null) {
            try {
                const res = await fetch(`${appointmentsBaseUrl}/${item.id}/status`, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ status: newStatus, cancel_reason: cancelReason })
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'حدث خطأ');

                if (newStatus === 'cancelled') {
                    this.items = this.items.filter(row => row.id !== item.id);
                    this.notify(data.message || 'تم إلغاء الموعد.');
                } else {
                    item.status = data.status;
                    if (newStatus === 'no_show') {
                        item.no_show_count = data.no_show_count;
                        item.is_banned = data.is_banned;
                        item.banned_until = data.banned_until;
                    }
                    this.notify(data.message);
                }
            } catch (e) {
                this.notify(e.message, true);
            }
        },

        openCancelModal(item) {
            this.cancelModal = { open: true, item: item, reason: '' };
        },

        async submitCancel() {
            const reason = this.cancelModal.reason.trim();
            if (!reason) {
                this.notify('يرجى إدخال سبب الإلغاء.', true);
                return;
            }
            const item = this.cancelModal.item;
            this.cancelModal.open = false;
            await this.changeStatus(item, 'cancelled', reason);
        },

        openCheckInModal(item) {
            this.checkInModal = { open: true, item: item, name: item.patient_name || '' };
        },

        async submitCheckIn(action) {
            try {
                const res = await fetch(`${appointmentsBaseUrl}/${this.checkInModal.item.id}/check-in`, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ action: action, name: this.checkInModal.name })
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'تعذر استكمال العملية');
                this.checkInModal.open = false;
                this.notify(data.message);
                window.location.reload();
            } catch (e) {
                this.notify(e.message, true);
            }
        },

        async resendWa(item) {
            try {
                const res = await fetch(`${appointmentsBaseUrl}/${item.id}/resend-wa`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    }
                });
                const data = await this.parseJsonResponse(res);
                item.wa_notify_status = data.wa_notify_status || item.wa_notify_status;
                this.notify(data.message, !res.ok);
            } catch (e) {
                this.notify(e.message, true);
            }
        },

        async markPhoneNotified(item) {
            try {
                const res = await fetch(`${appointmentsBaseUrl}/${item.id}/mark-phone-notified`, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    }
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'حدث خطأ');
                item.wa_notify_status = data.wa_notify_status;
                this.notify(data.message);
            } catch (e) {
                this.notify(e.message, true);
            }
        },

        async savePayment(item) {
            try {
                const res = await fetch(`${appointmentsBaseUrl}/${item.id}/payment`, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ payment_amount: item.payment_amount })
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'فشل حفظ الدفعة');
                item.payment_amount = data.payment_amount;
                this.notify(data.message);
            } catch (e) {
                this.notify(e.message, true);
            }
        },

        openBanModal(item) {
            this.banModal = { open: true, item: item, days: 30 };
        },

        async submitBan() {
            const item = this.banModal.item;
            const action = item.is_banned ? 'unban' : 'ban';
            try {
                const res = await fetch(`${patientsBaseUrl}/${item.patient_id}/ban`, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ action: action, ban_days: this.banModal.days })
                });
                const data = await this.parseJsonResponse(res);
                if (!res.ok) throw new Error(data.message || 'فشل تحديث الحظر');

                this.items.forEach(row => {
                    if (row.patient_id === item.patient_id) {
                        row.is_banned = data.is_banned;
                        row.banned_until = data.banned_until;
                    }
                });

                this.banModal.open = false;
                this.notify(data.message);
            } catch (e) {
                this.notify(e.message, true);
            }
        }
    }
}
</script>
@endpush
