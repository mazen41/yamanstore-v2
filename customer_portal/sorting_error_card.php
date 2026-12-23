<?php
$errorTitle = (string)($errorTitle ?? 'تعذر فتح صفحة الفرز');
$errorHint = (string)($errorHint ?? 'اطلب من مرسل رابط السلة إرسال رابط جديد.');
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
<link rel="stylesheet" href="../assets/css/portal-responsive.css">
<link rel="stylesheet" href="../../assets/css/portal-responsive.css">
</head>
<body class="min-h-screen bg-slate-50 px-4 py-8 text-slate-800">
    <main class="mx-auto flex min-h-[75vh] w-full max-w-lg items-center justify-center">
        <section class="w-full rounded-2xl border border-amber-200 bg-white p-6 text-center shadow-lg sm:p-8">
            <div class="mx-auto mb-4 grid h-14 w-14 place-items-center rounded-full bg-amber-100 text-2xl text-amber-700" aria-hidden="true">!</div>
            <h1 class="break-words text-xl font-bold"><?= htmlspecialchars($errorTitle, ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="mt-3 break-words leading-7 text-slate-600"><?= htmlspecialchars($errorHint, ENT_QUOTES, 'UTF-8') ?></p>
            <a href="javascript:history.back()" class="mt-6 inline-flex rounded-lg bg-indigo-600 px-5 py-2.5 font-semibold text-white hover:bg-indigo-700">رجوع</a>
        </section>
    </main>
<script>document.addEventListener('DOMContentLoaded',function(){document.querySelectorAll('table').forEach(function(t){if(t.parentElement&&!t.parentElement.classList.contains('portal-table-wrap')&&!t.parentElement.classList.contains('sort-table-wrap')){var w=document.createElement('div');w.className='portal-table-wrap';t.parentNode.insertBefore(w,t);w.appendChild(t);}});});</script>
</body>
</html>
