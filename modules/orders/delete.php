<?php
header('Content-Type: application/json; charset=utf-8');
http_response_code(410);
echo json_encode([
    'success' => false,
    'message' => 'حذف الطلبات محاسبياً لم يعد متاحاً حتى لا تضيع الدفعات أو القيود. ألغِ الطلب من قائمة الحالات ليبقى السجل ويُعكس القيد تلقائياً.'
], JSON_UNESCAPED_UNICODE);
