<?php
require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
if (!isMethod('POST')) jsonMethodNotAllowed('POST');
jsonError('الكتابة المباشرة في الخزينة عبر المسار العام معطلة. استخدم /api/financial/treasury-entry.php', 403);
