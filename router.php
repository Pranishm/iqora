<?php
/** Local preview router. Run with: php -S 127.0.0.1:8080 router.php */
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
if (preg_match('~(?:^|/)(?:\.|config/|includes/|lib/|sql/|tests/|scratch/|router\.php)~i', $path)
    || preg_match('~\.(sql|md|log|env|sh|py)$~i', $path)
    || (str_starts_with($path, '/uploads/') && !preg_match('~\.(pdf|txt|docx)$~i', $path))) {
    http_response_code(404); echo 'Not found'; return true;
}
return false;
