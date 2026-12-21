<?php
require_once __DIR__ . '/../../../core/bootstrap.php';
require_once __DIR__ . '/../../../api/middleware/auth.php';
if (!isMethod('PUT')) jsonMethodNotAllowed('PUT');
jsonError('التعديل المباشر في الخزينة عبر المسار العام معطل. استخدم /api/financial/treasury-edit.php', 403);
