<?php

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

if (($argv[1] ?? '') === '--child') {
    $case = $argv[2];
    $user = ['save' => $case === 'saved' ? 2 : 1];
    $uid = 42;
    $_SERVER['REQUEST_METHOD'] = $case === 'render' ? 'GET' : 'POST';
    $_POST = $case === 'render' ? [] : ['password' => 'secret', 'email' => $case === 'invalid' ? 'invalid' : 'hero@example.test'];
    $_SESSION = ['u' => 42];
    $queries = [];
    $messages = [];
    function checking($value) { return $value; }
    function fch($sql, $params) { return false; }
    function err($message) { $GLOBALS['messages'][] = $message; }
    function msg($message) { $GLOBALS['messages'][] = $message; }
    function hashPassword($password) { return 'hashed-password'; }
    function qry($sql, $params) { $GLOBALS['queries'][] = [$sql, $params]; }
    function UserEnter($uid) {}
    function head($title, $uid) {}
    function foot($uid) {}
    ob_start();
    register_shutdown_function(function () {
        $html = ob_get_clean();
        echo json_encode(['html' => $html, 'queries' => $GLOBALS['queries'], 'messages' => $GLOBALS['messages']]);
    });
    $source = file_get_contents(__DIR__ . '/../save.php');
    $source = str_replace('require_once __DIR__ . "/core/func.php";', '', $source);
    eval('?>' . $source);
    exit;
}

function runCase($case) {
    $process = proc_open([PHP_BINARY, __FILE__, '--child', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), "Could not start $case");
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, "$case failed: $errors");
    $result = json_decode($output, true);
    check(is_array($result), "$case returned invalid result: $output $errors");
    return $result;
}

$result = runCase('success');
check(count($result['queries']) === 1, 'Saving should update the account once');
[$sql, $params] = $result['queries'][0];
check(str_contains($sql, '`silver` = `silver` + 20') && str_contains($sql, '`gold` = `gold` + 10'), 'Saving should add 20 coins and 10 rubies');
check(str_contains($sql, '`premium` = 2') && $params[3] >= time() + 3 * 86400 - 10 && $params[3] <= time() + 3 * 86400 && $params[4] === 42, 'Saving should award three days of VIP to the current hero');
check(str_contains($result['messages'][0], '20 Gold Coins') && str_contains($result['messages'][0], '10 Rubies') && str_contains($result['messages'][0], '3 VIP Days'), 'Success message should describe all rewards');

foreach (['invalid', 'saved'] as $case) {
    check(runCase($case)['queries'] === [], "$case account should not receive rewards");
}
$result = runCase('render');
check(str_contains($result['html'], '20 Gold Coins') && str_contains($result['html'], '10 Rubies') && str_contains($result['html'], '3 VIP Days'), 'Save page should describe all rewards');

echo "Save account tests passed\n";
