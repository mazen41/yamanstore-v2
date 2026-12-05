<?php
declare(strict_types=1);

// Shared page shell for the Delegate Sorting pages. Requires includes/delegate_sorting.php
// and includes/csrf.php to be loaded first.

function ds_forbidden_and_exit(?string $ownershipHint = null): never
{
    http_response_code(403);
    $errorTitle = 'غير مصرح';
    $errorHint = $ownershipHint ?? 'هذه الصفحة متاحة لحسابات فرز المندوبين فقط. إذا كنت تعتقد أن هذا خطأ، تواصل مع إدارة يمان.';
    require __DIR__ . '/../sorting_error_card.php';
    exit;
}

function ds_render_fatal_error(Throwable $e): never
{
    error_log('[delegate_sorting] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    $errorTitle = 'تعذر تحميل الصفحة';
    $errorHint = 'حدث خطأ غير متوقع أثناء تحميل البيانات. يرجى المحاولة مرة أخرى أو التواصل مع الدعم.';
    require __DIR__ . '/../sorting_error_card.php';
    exit;
}

function ds_page_start(string $title, string $backHref = 'index.php', string $bodyClass = ''): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $csrf = yaman_csrf_token();
    ?><!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="ds-csrf" content="<?php echo ds_h($csrf); ?>">
    <meta name="color-scheme" content="light">
    <title><?php echo ds_h($title); ?> · فرز عملائي</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;600;700;800&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;600;700;800&display=swap"></noscript>
    <link rel="stylesheet" href="../../assets/css/delegate_sorting.css">
    <script src="../../assets/js/delegate_sorting.js" defer></script>
    <script src="../../assets/js/sku_scanner.js" defer></script>
    <script src="../../assets/js/delegate_live.js" defer></script>
    <script src="../../assets/js/arabic_validation.js" defer></script>
</head>
<body class="ds-body <?php echo ds_h($bodyClass); ?>">
<header class="ds-header">
    <div class="ds-wrap" style="padding-bottom:0">
        <div class="ds-header-row">
            <a class="ds-back" href="<?php echo ds_h($backHref); ?>"><span aria-hidden="true">→</span> رجوع</a>
            <h1><?php echo ds_h($title); ?></h1>
        </div>
    </div>
</header>
<main class="ds-wrap">
<?php
}

function ds_page_end(): void
{
    ?>
</main>
</body>
</html>
<?php
}

/** Progress line: sorted of total pieces. */
function ds_progress_html(int $sorted, int $total): string
{
    $pct = $total > 0 ? (int)round($sorted * 100 / $total) : 0;
    return '<div class="ds-progress-label"><span>مفروز</span><span class="ds-num">' . $sorted . '/' . $total . '</span></div>'
        . '<div class="ds-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $pct . '"><span style="width:' . $pct . '%"></span></div>';
}

function ds_state_badge(string $state): string
{
    $map = [
        'none' => ['لم يبدأ', 'ds-badge', 'fa-circle'],
        'partial' => ['جزئي', 'ds-badge warn', 'fa-hourglass-half'],
        'complete' => ['مكتمل', 'ds-badge ok', 'fa-check-circle'],
    ];
    [$label, $class] = $map[$state] ?? $map['none'];
    return '<span class="' . $class . '">' . ds_h($label) . '</span>';
}
