<?php

function check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function fch($sql, $params = []) {
    $stmt = $GLOBALS['db']->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
function townSquare() {
    global $uid, $user;
    ob_start();
    include __DIR__ . '/../templates/index.php';
    return ob_get_clean();
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY);
    CREATE TABLE arena_challenges (challenger_id INTEGER, opponent_id INTEGER, status TEXT, created_at INTEGER);
    INSERT INTO users VALUES (1), (2), (3)");
$uid = 1;
$user = [];
check(!str_contains(townSquare(), 'arena-challenge-badge'), 'No badge should appear without incoming challenges');

$insert = $db->prepare('INSERT INTO arena_challenges VALUES (?, ?, ?, ?)');
$now = time();
$insert->execute([2, 1, 'pending', $now]);
$insert->execute([1, 2, 'pending', $now]);
$insert->execute([2, 3, 'pending', $now]);
$insert->execute([2, 1, 'resolved', $now]);
$insert->execute([2, 1, 'rejected', $now]);
$insert->execute([2, 1, 'expired', $now]);
$insert->execute([2, 1, 'pending', $now - 172801]);
$insert->execute([99, 1, 'pending', $now]);
$html = townSquare();
check(str_contains($html, 'aria-label="Arena, 1 incoming challenge"'), 'Only current incoming challenges from existing players should be counted');
check(str_contains($html, 'class="arena-challenge-badge" aria-hidden="true">1</span>'), 'Singular badge missing');

for ($i = 0; $i < 11; $i++) {
    $insert->execute([3, 1, 'pending', $now]);
}
$html = townSquare();
check(str_contains($html, 'aria-label="Arena, 12 incoming challenges"'), 'Badge should count all current challenges, not just the first page');
check(str_contains($html, 'class="arena-challenge-badge" aria-hidden="true">12</span>'), 'Plural badge missing');
$db->exec("UPDATE arena_challenges SET status = 'resolved' WHERE opponent_id = 1 AND status = 'pending'");
check(!str_contains(townSquare(), 'arena-challenge-badge'), 'Badge should disappear after challenges are resolved');

foreach (['style.css', 'style.min.css'] as $stylesheet) {
    $css = file_get_contents(__DIR__ . '/../style/' . $stylesheet);
    check(preg_match('/\.arena-challenge-badge\s*\{[^}]*position:\s*absolute;[^}]*top:\s*1px;[^}]*right:\s*2px;/s', $css) === 1, 'Arena badge positioning missing');
}
echo "Arena notification tests passed\n";
