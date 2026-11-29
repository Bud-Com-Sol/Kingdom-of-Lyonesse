<?php
$location = true;
require_once __DIR__ . "/core/func.php";
require_once __DIR__ . "/core/arena_combat.php";

$arena = (int)($user['arena'] ?? 0);
$energy = abs((int)($_GET['coll'] ?? 0));

if ($energy === 2 && $arena <= 0 && (int)($user['gold'] ?? 0) >= 10) {
    qry("UPDATE `users` SET `arena` = 20, `gold` = `gold` - 10 WHERE `id` = ? AND `arena` <= 0 AND `gold` >= 10 LIMIT 1", [$uid]);
    msg("Arena energy refilled (+20 Battles)!");
    header('Location: /arena.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = checking($_POST['action'] ?? '');
    $opponentId = (int)($_POST['opponent_id'] ?? 0);
    $challengeId = (int)($_POST['challenge_id'] ?? 0);

    try {
        if ($action === 'challenge') {
            $opponent = fch(
                "SELECT `id`, `level` FROM `users` WHERE `id` = ? AND `id` <> ? AND `start` >= 4 LIMIT 1",
                [$opponentId, $uid]
            );
            if (!$opponent || abs((int)$opponent['level'] - (int)$user['level']) > 5) {
                throw new RuntimeException("Choose an active player within 5 levels of your hero.");
            }
            if ($arena <= 0) {
                throw new RuntimeException("You need an available Arena battle to challenge a player.");
            }

            $recentChallenge = fch(
                "SELECT `id` FROM `arena_challenges` WHERE `challenger_id` = ? AND `opponent_id` = ? AND `created_at` >= ? LIMIT 1",
                [$uid, $opponentId, time() - 86400]
            );
            if ($recentChallenge) {
                throw new RuntimeException("You have already challenged this player in the last 24 hours.");
            }

            $stats = effectiveCombatStats($user);
            $statsJson = json_encode($stats);
            if ($statsJson === false) {
                throw new RuntimeException("Could not save your combat stats.");
            }

            $BaseConnect->beginTransaction();
            $consumeEnergy = $BaseConnect->prepare("UPDATE `users` SET `arena` = `arena` - 1 WHERE `id` = ? AND `arena` > 0");
            $consumeEnergy->execute([$uid]);
            if ($consumeEnergy->rowCount() !== 1) {
                throw new RuntimeException("You need an available Arena battle to challenge a player.");
            }
            $insertChallenge = $BaseConnect->prepare(
                "INSERT INTO `arena_challenges` (`challenger_id`, `opponent_id`, `challenger_stats`, `status`, `battle_log`, `created_at`) VALUES (?, ?, ?, 'pending', '', ?)"
            );
            $insertChallenge->execute([$uid, $opponentId, $statsJson, time()]);
            $BaseConnect->commit();
            msg("Challenge sent. One Arena battle was used.");
        } elseif ($action === 'accept' || $action === 'reject') {
            $BaseConnect->beginTransaction();
            $loadChallenge = $BaseConnect->prepare(
                "SELECT * FROM `arena_challenges` WHERE `id` = ? AND `opponent_id` = ? AND `status` = 'pending' FOR UPDATE"
            );
            $loadChallenge->execute([$challengeId, $uid]);
            $challenge = $loadChallenge->fetch(PDO::FETCH_ASSOC);
            if (!$challenge) {
                throw new RuntimeException("This challenge is no longer available.");
            }

            if ($action === 'reject') {
                $reject = $BaseConnect->prepare("UPDATE `arena_challenges` SET `status` = 'rejected', `resolved_at` = ? WHERE `id` = ?");
                $reject->execute([time(), $challengeId]);
                $refund = $BaseConnect->prepare("UPDATE `users` SET `arena` = LEAST(20, `arena` + 1) WHERE `id` = ?");
                $refund->execute([(int)$challenge['challenger_id']]);
                $BaseConnect->commit();
                msg("Challenge declined. The challenger’s Arena battle was refunded.");
            } elseif ((int)$challenge['created_at'] < time() - 172800) {
                $expire = $BaseConnect->prepare("UPDATE `arena_challenges` SET `status` = 'expired', `resolved_at` = ? WHERE `id` = ?");
                $expire->execute([time(), $challengeId]);
                $refund = $BaseConnect->prepare("UPDATE `users` SET `arena` = LEAST(20, `arena` + 1) WHERE `id` = ?");
                $refund->execute([(int)$challenge['challenger_id']]);
                $BaseConnect->commit();
                msg("This challenge expired. The challenger’s Arena battle was refunded.");
            } else {
                $challenger = fch("SELECT `id`, `login`, `level` FROM `users` WHERE `id` = ? LIMIT 1", [(int)$challenge['challenger_id']]);
                if (!$challenger || abs((int)$challenger['level'] - (int)$user['level']) > 5) {
                    throw new RuntimeException("This player is no longer within your Arena level range.");
                }

                $challengerStats = json_decode($challenge['challenger_stats'], true);
                if (!is_array($challengerStats) || !isset($challengerStats['power'], $challengerStats['block'], $challengerStats['health'])) {
                    throw new RuntimeException("The saved challenge stats are invalid.");
                }

                $result = resolveArenaDuel($challengerStats, effectiveCombatStats($user));
                $winnerId = $result['winner'] === 1
                    ? (int)$challenge['challenger_id']
                    : ($result['winner'] === 2 ? $uid : 0);
                $resultLog = "Challenger: {$challenger['login']} (remaining HP: {$result['challenger_hp']})\n"
                    . "Opponent: " . ($user['login'] ?? 'Player') . " (remaining HP: {$result['opponent_hp']})\n"
                    . $result['log'];

                $finishChallenge = $BaseConnect->prepare(
                    "UPDATE `arena_challenges` SET `status` = 'resolved', `winner_id` = ?, `battle_log` = ?, `resolved_at` = ? WHERE `id` = ? AND `status` = 'pending'"
                );
                $finishChallenge->execute([$winnerId, $resultLog, time(), $challengeId]);
                if ($finishChallenge->rowCount() !== 1) {
                    throw new RuntimeException("This challenge was already resolved.");
                }

                $challengerRewardCoins = clanRewardAmount((int)$challenge['challenger_id'], $winnerId === (int)$challenge['challenger_id'] ? 40 : 20);
                $challengerRewardExp = clanRewardAmount((int)$challenge['challenger_id'], $winnerId === (int)$challenge['challenger_id'] ? 40 : 20);
                $opponentRewardCoins = clanRewardAmount($uid, $winnerId === $uid ? 40 : 20);
                $opponentRewardExp = clanRewardAmount($uid, $winnerId === $uid ? 40 : 20);

                $updateRewards = $BaseConnect->prepare(
                    "UPDATE `users` SET `silver` = `silver` + ?, `exp` = `exp` + ?, `arena_tav` = `arena_tav` + 1, `tour` = `tour` + ?, `kills_pvp` = `kills_pvp` + ? WHERE `id` = ?"
                );
                $updateRewards->execute([$challengerRewardCoins, $challengerRewardExp, $winnerId === (int)$challenge['challenger_id'] ? 1 : 0, $winnerId === (int)$challenge['challenger_id'] ? 1 : 0, (int)$challenge['challenger_id']]);
                $updateRewards->execute([$opponentRewardCoins, $opponentRewardExp, $winnerId === $uid ? 1 : 0, $winnerId === $uid ? 1 : 0, $uid]);
                $BaseConnect->commit();

                $challengerName = htmlspecialchars($challenger['login'], ENT_QUOTES, 'UTF-8');
                msg($winnerId === 0 ? "The Arena duel ended in a draw." : ($winnerId === $uid ? "Victory! You defeated {$challengerName}." : "Defeat. {$challengerName} won the duel."));
            }
        } else {
            throw new RuntimeException("Unknown Arena action.");
        }
    } catch (Throwable $error) {
        if ($BaseConnect->inTransaction()) {
            $BaseConnect->rollBack();
        }
        err($error->getMessage());
    }

    header('Location: /arena.php');
    exit();
}

$BaseConnect->beginTransaction();
$expiredQuery = $BaseConnect->prepare(
    "SELECT `id`, `challenger_id` FROM `arena_challenges` WHERE `status` = 'pending' AND `created_at` < ? FOR UPDATE"
);
$expiredQuery->execute([time() - 172800]);
$expiredChallenges = $expiredQuery->fetchAll(PDO::FETCH_ASSOC);
$expireChallenge = $BaseConnect->prepare(
    "UPDATE `arena_challenges` SET `status` = 'expired', `resolved_at` = ? WHERE `id` = ? AND `status` = 'pending'"
);
$refundExpired = $BaseConnect->prepare("UPDATE `users` SET `arena` = LEAST(20, `arena` + 1) WHERE `id` = ?");
foreach ($expiredChallenges as $expired) {
    $expireChallenge->execute([time(), (int)$expired['id']]);
    if ($expireChallenge->rowCount() === 1) {
        $refundExpired->execute([(int)$expired['challenger_id']]);
    }
}
$BaseConnect->commit();

$incomingQuery = $BaseConnect->prepare(
    "SELECT c.*, u.`login`, u.`level` FROM `arena_challenges` c INNER JOIN `users` u ON u.`id` = c.`challenger_id` WHERE c.`opponent_id` = ? AND c.`status` = 'pending' ORDER BY c.`created_at` DESC LIMIT 10"
);
$incomingQuery->execute([$uid]);
$incomingChallenges = $incomingQuery->fetchAll(PDO::FETCH_ASSOC);

$outgoingQuery = $BaseConnect->prepare(
    "SELECT c.*, u.`login` FROM `arena_challenges` c INNER JOIN `users` u ON u.`id` = c.`opponent_id` WHERE c.`challenger_id` = ? AND c.`status` = 'pending' ORDER BY c.`created_at` DESC LIMIT 10"
);
$outgoingQuery->execute([$uid]);
$outgoingChallenges = $outgoingQuery->fetchAll(PDO::FETCH_ASSOC);

$historyQuery = $BaseConnect->prepare(
    "SELECT c.*, a.`login` AS `challenger_login`, o.`login` AS `opponent_login` FROM `arena_challenges` c LEFT JOIN `users` a ON a.`id` = c.`challenger_id` LEFT JOIN `users` o ON o.`id` = c.`opponent_id` WHERE (c.`challenger_id` = ? OR c.`opponent_id` = ?) AND c.`status` IN ('resolved', 'rejected', 'expired') ORDER BY c.`resolved_at` DESC LIMIT 10"
);
$historyQuery->execute([$uid, $uid]);
$history = $historyQuery->fetchAll(PDO::FETCH_ASSOC);

$level = (int)($user['level'] ?? 1);
$playersQuery = $BaseConnect->prepare(
    "SELECT `id`, `login`, `level`, `power`, `block`, `health`, `morale_until`, `faction` FROM `users` WHERE `id` <> ? AND `start` >= 4 AND `level` BETWEEN ? AND ? AND `time_on` >= ? ORDER BY ABS(`level` - ?), `time_on` DESC LIMIT 10"
);
$playersQuery->execute([$uid, max(1, $level - 5), $level + 5, time() - 2592000, $level]);
$players = $playersQuery->fetchAll(PDO::FETCH_ASSOC);

head("Player Arena", $uid);
?>

<style>
.arena-impact-overlay {
    position: fixed;
    inset: 0;
    z-index: 999998;
    display: grid;
    place-items: center;
    background: radial-gradient(ellipse at center, rgba(255, 255, 255, 0.78), rgba(226, 234, 247, 0.72) 42%, rgba(9, 11, 16, 0.58) 100%);
}

.arena-impact-cloud {
    position: relative;
    isolation: isolate;
    display: grid;
    place-items: center;
    width: min(90vw, 560px);
    aspect-ratio: 1.7;
}

.arena-impact-cloud::before {
    position: absolute;
    z-index: -1;
    inset: 8% 7%;
    content: "";
    background:
        radial-gradient(ellipse at 50% 72%, #fff 0 32%, transparent 33%),
        radial-gradient(ellipse at 25% 62%, #fff 0 19%, transparent 20%),
        radial-gradient(ellipse at 40% 43%, #fff 0 26%, transparent 27%),
        radial-gradient(ellipse at 62% 41%, #fff 0 29%, transparent 30%),
        radial-gradient(ellipse at 80% 61%, #fff 0 18%, transparent 19%);
    filter: drop-shadow(0 14px 18px rgba(25, 34, 52, 0.26));
}

.arena-impact-cloud::after {
    position: absolute;
    z-index: -1;
    inset: -4% -3%;
    content: "";
    pointer-events: none;
    background:
        radial-gradient(ellipse at 13% 38%, #8f1515 0 1.5%, transparent 1.9%),
        radial-gradient(ellipse at 17% 25%, #b51d14 0 2.4%, transparent 2.8%),
        radial-gradient(ellipse at 22% 18%, #8f1515 0 0.9%, transparent 1.3%),
        radial-gradient(ellipse at 27% 82%, #a51414 0 1.7%, transparent 2.1%),
        radial-gradient(ellipse at 34% 91%, #8f1515 0 0.8%, transparent 1.2%),
        radial-gradient(ellipse at 72% 14%, #a51414 0 1.8%, transparent 2.2%),
        radial-gradient(ellipse at 78% 21%, #8f1515 0 0.9%, transparent 1.3%),
        radial-gradient(ellipse at 84% 32%, #b51d14 0 2.2%, transparent 2.6%),
        radial-gradient(ellipse at 88% 66%, #8f1515 0 1.4%, transparent 1.8%),
        radial-gradient(ellipse at 79% 82%, #a51414 0 2%, transparent 2.4%),
        radial-gradient(ellipse at 69% 89%, #8f1515 0 0.8%, transparent 1.2%);
    animation: arena-impact-splatter 0.32s ease-out both;
}

.arena-impact-word {
    position: absolute;
    color: #b51d14;
    font-family: var(--font-heading);
    font-size: clamp(2.8rem, 11vw, 6.5rem);
    font-weight: 900;
    line-height: 1;
    text-shadow: 3px 4px 0 #fff, 6px 7px 0 rgba(28, 37, 54, 0.24);
    opacity: 0;
    animation: arena-impact-pop 0.72s cubic-bezier(0.18, 0.85, 0.28, 1.2) both;
}

.arena-impact-word:nth-child(2) { animation-delay: 0.56s; color: #1768a6; }
.arena-impact-word:nth-child(3) { animation-delay: 1.12s; color: #bd7100; }
.arena-impact-word:nth-child(4) { animation-delay: 1.68s; }

@keyframes arena-impact-pop {
    0% { opacity: 0; transform: scale(0.25) rotate(-16deg); }
    18% { opacity: 1; transform: scale(1.18) rotate(5deg); }
    35% { transform: scale(0.96) rotate(-3deg); }
    55%, 100% { opacity: 0; transform: scale(1.08) rotate(2deg); }
}

@keyframes arena-impact-splatter {
    from { opacity: 0; transform: scale(0.72); }
    to { opacity: 1; transform: scale(1); }
}

@media (prefers-reduced-motion: reduce) {
    .arena-impact-word {
        animation-duration: 0.42s;
        animation-timing-function: ease-out;
    }

    .arena-impact-cloud::after {
        animation: none;
    }

    @keyframes arena-impact-pop {
        0% { opacity: 0; }
        20% { opacity: 1; }
        100% { opacity: 0; }
    }
}
</style>

<div class="tophead cntr">
    <div class="title cntr"><span class="color">Player Arena</span></div>
    <div class="hrs"></div>
    Challenge a real player within 5 levels. The duel uses the challenger’s stats when sent and your current stats when accepted.
    <br><br>
    Available Battles: <b><?php echo $arena; ?> / 20</b>
    <?php if ($arena <= 0) { ?>
        <br><a class="button button_amber" href="?coll=1">Refill Energy</a>
    <?php } ?>
</div>

<?php if ($energy === 1 && $arena <= 0) { ?>
    <div class="tophead2 cntr">
        Refill 20 Arena battles for 10 Rubies?<br><br>
        <a class="button" href="?coll=2">Yes, refill</a>
        <a class="button button_danger" href="/arena.php">Cancel</a>
    </div>
<?php } ?>

<div class="tophead2">
    <div class="title cntr"><span class="color">Available Opponents</span></div>
    <?php if (!$players) { ?>
        <div class="cntr">No active players within your level range are available right now.</div>
    <?php } else { foreach ($players as $player) {
        $opponentStats = effectiveCombatStats($player);
    ?>
        <div class="tophead cntr">
            <a href="/profile.php?id=<?php echo (int)$player['id']; ?>"><b><?php echo htmlspecialchars($player['login']); ?></b></a>
            <small>Level <?php echo (int)$player['level']; ?> ·
                <img src="/images/power.png" width="14" height="14" alt="Power"> <?php echo $opponentStats['power']; ?>
                <img src="/images/block.png" width="14" height="14" alt="Defense"> <?php echo $opponentStats['block']; ?>
                <img src="/images/health.png" width="14" height="14" alt="Health"> <?php echo $opponentStats['health']; ?>
            </small>
            <?php if ($arena > 0) { ?>
                <form method="post" action="/arena.php">
                    <input type="hidden" name="action" value="challenge">
                    <input type="hidden" name="opponent_id" value="<?php echo (int)$player['id']; ?>">
                    <button class="button" type="submit">Challenge (1 battle)</button>
                </form>
            <?php } ?>
        </div>
    <?php }} ?>
</div>

<?php if ($incomingChallenges) { ?>
    <div class="tophead2">
        <div class="title cntr"><span class="color">Incoming Challenges</span></div>
        <?php foreach ($incomingChallenges as $challenge) { ?>
            <div class="tophead cntr">
                <b><?php echo htmlspecialchars($challenge['login']); ?></b> (Level <?php echo (int)$challenge['level']; ?>)
                <small>· <?php echo htmlspecialchars(clock((int)$challenge['created_at'])); ?></small>
                <form method="post" action="/arena.php">
                    <input type="hidden" name="challenge_id" value="<?php echo (int)$challenge['id']; ?>">
                    <div><button class="button" type="submit" name="action" value="accept" data-arena-fight>Accept &amp; Fight</button></div>
                    <div><button class="button button_danger" type="submit" name="action" value="reject">Decline Fight</button></div>
                </form>
            </div>
        <?php } ?>
    </div>
<?php } ?>

<?php if ($outgoingChallenges) { ?>
    <div class="tophead2">
        <div class="title cntr"><span class="color">Pending Challenges You Sent</span></div>
        <?php foreach ($outgoingChallenges as $challenge) { ?>
            <div class="tophead cntr">
                Waiting for <b><?php echo htmlspecialchars($challenge['login']); ?></b>
                <small>· Expires after 48 hours · <?php echo htmlspecialchars(clock((int)$challenge['created_at'])); ?></small>
            </div>
        <?php } ?>
    </div>
<?php } ?>

<?php if ($history) { ?>
    <div class="tophead2">
        <div class="title cntr"><span class="color">Recent Results</span></div>
        <?php foreach ($history as $match) {
            $challengerName = $match['challenger_login'] ?? 'Former player';
            $opponentName = $match['opponent_login'] ?? 'Former player';
            if ($match['status'] === 'resolved') {
                $result = (int)$match['winner_id'] === 0
                    ? 'Draw'
                    : ((int)$match['winner_id'] === $uid ? 'You won' : 'You lost');
            } else {
                $result = ucfirst($match['status']);
            }
        ?>
            <details class="tophead cntr">
                <summary><?php echo htmlspecialchars($result . ': ' . $challengerName . ' vs ' . $opponentName); ?></summary>
                <?php if ($match['battle_log']) { ?><pre><?php echo htmlspecialchars($match['battle_log']); ?></pre><?php } ?>
            </details>
        <?php } ?>
    </div>
<?php } ?>

<script defer src="/style/arena-fight.js?v=1"></script>
<?php
foot($uid);
?>
