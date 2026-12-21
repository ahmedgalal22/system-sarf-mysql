<?php
require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
if (!isMethod('DELETE')) jsonMethodNotAllowed('DELETE');
jsonError('الحذف المباشر في الخزينة عبر المسار العام معطل. استخدم /api/financial/treasury-delete.php', 403);
