<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#0f766e">
    <title>{{ $policy['title'] }}</title>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap" rel="stylesheet">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>body { font-family: 'Cairo', sans-serif; }</style>
</head>
<body class="bg-slate-50 text-slate-800 min-h-screen py-8 px-4">
    <main class="max-w-3xl mx-auto bg-white rounded-2xl shadow-sm border border-slate-200 overflow-hidden">
        <header class="bg-teal-700 text-white px-6 py-5">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-teal-800 text-teal-100">
                    KVKK {{ $policy['version'] }}
                </span>
                @if(!empty($policy['effective_date']))
                    <span class="text-xs text-teal-100">
                        تاريخ السريان / Yürürlük Tarihi: {{ $policy['effective_date'] }}
                    </span>
                @endif
            </div>
            <h1 class="text-xl sm:text-2xl font-bold mt-3 leading-snug">
                {{ $policy['title'] }}
            </h1>
        </header>

        <section class="p-6 sm:p-8 space-y-6">
            <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 sm:p-5 text-sm sm:text-base leading-relaxed whitespace-pre-line text-slate-700">{{ $policy['body_text'] }}</div>

            <footer class="border-t border-slate-200 pt-4 text-xs text-slate-500 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
                <div>
                    الإصدار / Versiyon: <span class="font-mono font-semibold text-slate-700">{{ $policy['version'] }}</span>
                </div>
                <div class="break-all">
                    SHA-256: <span class="font-mono text-slate-700">{{ $policy['policy_text_hash'] }}</span>
                </div>
            </footer>
        </section>
    </main>
</body>
</html>
