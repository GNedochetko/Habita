<?php
// Development-server equivalent of the Azure Nginx photo rule.
$path=rawurldecode((string)parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH));
// The PHP server otherwise falls back to index.php for removed endpoints.
if (preg_match('~(?:^|/)(?:habita-reports\.php|calendar[^/]*\.php|summary-reports[^/]*\.php|units_view\.php)$~',$path)
    || (str_ends_with($path,'.php') && !is_file(__DIR__.$path))) {
    http_response_code(404); echo 'Página não encontrada.'; return true;
}
if (str_starts_with($path,'/images/')) {
    $_GET['file']=substr($path,8);
    require __DIR__.'/habita-photo.php';
    return true;
}
return false;
