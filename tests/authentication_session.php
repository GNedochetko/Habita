<?php
// Isolated regression scenarios: each invocation gets fresh session/static state.
require dirname(__DIR__).'/app/resources/lib/Authentication.php';
define('MULTI_TENANTS', false);
define('SESSION_NAME', 'HabitaSessionTest');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$scenario = $argv[1] ?? 'guest';
$queries = 0;
$directory = sys_get_temp_dir().'/habita-session-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
ini_set('session.save_path', $scenario === 'unavailable' ? $directory.'/missing' : $directory);
// The application suppresses warnings; failures must still terminate explicitly.
error_reporting(E_ERROR | E_PARSE);

function config($key) {
    return $key === 'appURI' ? '' : ['anonymousGroup'=>'anonymous', 'anonymousMember'=>'guest', 'adminUsername'=>'admin'];
}
function makeSafe($value) { return $value; }
function sqlValue($query) {
    global $queries;
    if(++$queries > 10) throw new RuntimeException('Autenticação recursiva.');
    return str_contains($query, 'membership_groups') ? '1' : 'guest';
}
function sql($query, &$options) { return true; }
function db_fetch_assoc($result) {
    return ['groupID'=>1, 'name'=>'anonymous', 'email'=>'', 'custom1'=>'', 'custom2'=>'', 'custom3'=>'', 'custom4'=>'', 'isBanned'=>0, 'isApproved'=>1, 'signupDate'=>'2026-01-01', 'comments'=>''];
}
function app_datetime($value) { return $value; }
function check($condition, $message) {
    if(!$condition) throw new RuntimeException($message);
}

try {
    if($scenario === 'unavailable') {
        try {
            Authentication::getUser();
            throw new RuntimeException('Falha de sessão não foi detectada.');
        } catch(RuntimeException $exception) {
            check(str_contains($exception->getMessage(), 'Não foi possível iniciar a sessão'), 'Falha de sessão não gerou erro explícito.');
            check($queries === 0, 'Falha de sessão ainda consultou autenticação.');
        }
    } else {
        $user = Authentication::getUser();
        check($user['username'] === 'guest' && !$user['admin'], 'Visitante deve permanecer sem privilégios.');
        check($queries === 2 && session_status() === PHP_SESSION_ACTIVE, 'Visitante deve ser inicializado uma única vez.');
        $sessionId = session_id();
        $_SESSION['persistence-marker'] = 'preserved';
        session_write_close();
        // A closed session still has an ID; initSession must reopen its storage.
        Authentication::initSession();
        check(session_status() === PHP_SESSION_ACTIVE && session_id() === $sessionId, 'Sessão encerrada não foi reaberta.');
        check($_SESSION['persistence-marker'] === 'preserved', 'Estado da sessão não foi preservado.');
        $_SESSION['memberID'] = 'admin';
        $user = Authentication::getUser(true);
        check($user['username'] === 'admin' && $user['admin'], 'Recarga do usuário autenticado falhou.');
        check($queries === 2, 'Usuário autenticado consultou novamente a identidade anônima.');
    }
    echo "Sessões/autenticação: $scenario passou.\n";
} finally {
    if(session_status() === PHP_SESSION_ACTIVE) session_write_close();
    foreach(glob($directory.'/*') as $file) unlink($file);
    rmdir($directory);
}
