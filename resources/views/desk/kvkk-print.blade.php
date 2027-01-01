<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $paperRef }}</title>
    <style>
        body { font-family: Arial, Tahoma, sans-serif; color: #0f172a; margin: 24px; line-height: 1.6; }
        .container { max-width: 800px; margin: 0 auto; border: 1px solid #cbd5e1; padding: 24px; border-radius: 8px; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f766e; padding-bottom: 12px; margin-bottom: 16px; }
        .archive-code { font-size: 20px; font-weight: bold; font-family: monospace; color: #0f766e; }
        .meta { font-size: 12px; color: #475569; }
        .box { background: #f8fafc; border: 1px solid #e2e8f0; padding: 14px; border-radius: 6px; margin-bottom: 16px; }
        .policy-text { white-space: pre-line; font-size: 13px; background: #ffffff; border: 1px solid #e2e8f0; padding: 14px; border-radius: 6px; margin-bottom: 20px; }
        .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-top: 28px; }
        .sig-box { border-top: 1px dashed #64748b; padding-top: 8px; font-size: 13px; }
        .no-print { margin-bottom: 16px; }
        @media print {
            .no-print { display: none !important; }
            body { margin: 0; }
            .container { border: none; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="no-print">
        <button onclick="window.print()" style="background:#0f766e;color:#fff;border:none;padding:10px 18px;border-radius:6px;cursor:pointer;font-weight:bold;">
            طباعة / حفظ كـ PDF ({{ $paperRef }}.pdf)
        </button>
    </div>

    <div class="container">
        <div class="header">
            <div>
                <h1 style="margin:0;font-size:18px;">{{ $policy['title'] }}</h1>
                <div class="meta">
                    الإصدار / Versiyon: <strong>{{ $policy['version'] }}</strong>
                    | SHA-256: <span style="font-family:monospace;">{{ substr($policy['policy_text_hash'], 0, 16) }}</span>
                </div>
            </div>
            <div style="text-align:left;">
                <div class="archive-code">{{ $paperRef }}</div>
                <div class="meta">Scan filename: {{ $paperRef }}.pdf</div>
            </div>
        </div>

        <div class="box">
            <div><strong>اسم المريض (حسب الهوية/الجواز):</strong> {{ $patientName }}</div>
            <div><strong>الطبيب:</strong> {{ $providerName }}</div>
            <div><strong>تاريخ ووقت الموعد:</strong> {{ $appointmentDate }} — {{ $appointmentTime }}</div>
        </div>

        <div class="policy-text">{{ $policy['body_text'] }}</div>

        <div class="signatures">
            <div class="sig-box">
                <strong>توقيع المريض / Hasta İmzası:</strong><br>
                الاسم: {{ $patientName }}<br>
                التاريخ والوقت: ____________________
            </div>
            <div class="sig-box">
                <strong>توقيع موظف الاستقبال الشاهد / Sekreter Onayı:</strong><br>
                الاسم: {{ $witnessName }}<br>
                التاريخ والوقت: ____________________
            </div>
        </div>
    </div>
</body>
</html>
