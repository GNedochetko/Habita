<?php
// Readiness probe: no user session, credentials or database details in the response.
require __DIR__.'/settings-manager.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if(!detect_config(false)) throw new RuntimeException('not-ready');
    $db=db_connect(config('dbServer'),config('dbUsername'),config('dbPassword'),config('dbDatabase'),(int)config('dbPort'),null,config('dbSSL'));
    if (!$db || !mysqli_query($db,'SELECT 1 FROM habita_profiles LIMIT 1')) throw new RuntimeException('not-ready');
    echo '{"status":"ok"}';
} catch(Throwable $e) { http_response_code(503); echo '{"status":"unavailable"}'; }
