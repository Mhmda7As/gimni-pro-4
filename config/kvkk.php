<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Active KVKK Policy Version
    |--------------------------------------------------------------------------
    |
    | Bump this version (e.g. 'v1.1') whenever the clinic updates its KVKK
    | Aydınlatma Metni / Açık Rıza text. Returning patients will automatically
    | be prompted to re-consent to the new version.
    |
    */
    'current_version' => (string) env('KVKK_POLICY_VERSION', 'v1.0'),

    /*
    |--------------------------------------------------------------------------
    | Immutable KVKK Policy Versions
    |--------------------------------------------------------------------------
    |
    | Keep every historical version here so consent proof hashes and public
    | policy URLs remain verifiable and readable over time.
    |
    | IMPORTANT: Replace [CLINIC_LEGAL_NAME], [CLINIC_ADDRESS], and
    | [CLINIC_CONTACT_EMAIL] with lawyer-approved clinic details before launch.
    |
    */
    'versions' => [
        'v1.0' => [
            'title' => 'KVKK Aydınlatma Metni ve Açık Rıza Beyanı / سياسة حماية البيانات الشخصية (KVKK)',
            'effective_date' => '2027-01-01 (Configurable Placeholder)',
            'body_text' => <<<'TEXT'
KVKK AYDINLATMA METNİ VE AÇIK RIZA BEYANI (v1.0)
سياسة حماية البيانات الشخصية والموافقة الصريحة (KVKK)

1. Veri Sorumlusu / مسؤول البيانات:
[CLINIC_LEGAL_NAME]
Adres / العنوان: [CLINIC_ADDRESS]
E-posta / البريد الإلكتروني: [CLINIC_CONTACT_EMAIL]

2. İşlenen Kişisel Veriler / البيانات الشخصية المعالجة:
Randevu oluşturma, kimlik doğrulama ve klinik iletişim süreçlerinin yürütülmesi amacıyla; Kimlik/Pasaport üzerinde yer alan Ad-Soyad bilginiz, WhatsApp telefon numaranız (wa_id), seçtiğiniz branş, doktor ve randevu tarih/saat bilgileriniz işlenmektedir.
تتم معالجة الاسم الكامل المطابق للهوية أو جواز السفر، ورقم الواتساب، والتخصص والطبيب وموعد الحجز وذلك لتنظيم المواعيد الطبية والتواصل مع المريض.

3. İşleme Amacı ve Hukuki Sebep / الغرض والأساس القانوني:
6698 sayılı Kişisel Verilerin Korunması Kanunu (KVKK) uyarınca sağlık randevularının planlanması, randevu hatırlatma/iptal bildirimlerinin iletilmesi ve yasal yükümlülüklerin yerine getirilmesi amacıyla açık rızanıza dayanılarak işlenmektedir.
يتم حفظ سجل الموافقة الإلكترونية (النسخة، التوقيت، الاسم المصرح به) كإثبات قانوني للموافقة الصريحة وفق القانون رقم 6698.

4. Haklarınız / حقوقكم:
KVKK'nın 11. maddesi kapsamındaki taleplerinizi ve rıza geri çekme başvurularınızı [CLINIC_CONTACT_EMAIL] adresi üzerinden kliniğimize iletebilirsiniz.
TEXT,
        ],
    ],
];
