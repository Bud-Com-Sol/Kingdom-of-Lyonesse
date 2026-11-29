<?php
require_once __DIR__ . '/core/func.php';

$login   = number($_GET['login'] ?? 0);
$password = number($_GET['password'] ?? 0);
$start   = number($_GET['start'] ?? 0);
$ref     = number($_GET['ref'] ?? 0);
$agreee  = number($_GET['agreee'] ?? 0);
$exit    = number($_GET['exit'] ?? 0);
$rules   = number($_GET['rules'] ?? 0);
$help    = number($_GET['help'] ?? 0);
$r       = rand(100000, 900000);

if (empty($_SESSION['cookie_consent_token'])) {
    $_SESSION['cookie_consent_token'] = bin2hex(random_bytes(32));
}
$cookieConsentToken = $_SESSION['cookie_consent_token'];
$hasCookieConsent = ($_COOKIE['lyonesse_cookie_consent'] ?? '') === 'accepted';

if (isset($_GET['accept_cookies'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Cookie acceptance must be submitted from the landing page.');
    }

    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($cookieConsentToken, $submittedToken)) {
        http_response_code(403);
        exit('Unable to verify cookie acceptance. Please reload the page and try again.');
    }

    $cookieOptions = [
        'expires' => time() + 180 * 24 * 60 * 60,
        'path' => '/',
        'secure' => (bool)(session_get_cookie_params()['secure'] ?? false),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
    if (!setcookie('lyonesse_cookie_consent', 'accepted', $cookieOptions)) {
        throw new RuntimeException('Unable to save cookie consent.');
    }

    unset($_SESSION['cookie_consent_token']);
    header('Location: /' . ($ref > 0 ? '?ref=' . $ref : ''));
    exit();
}

// Logout Action
if ($exit == 1) {
    UserExit($uid);
    header('Location: /');
    exit();
}

$attemptingGameEntry = ($start == 1 && !$uid)
    || ($login == 1 && isset($_GET['enter']))
    || (isset($_GET['id'], $_GET['hash'], $_GET['enter']));
if (!$hasCookieConsent && $attemptingGameEntry) {
    header('Location: /' . ($ref > 0 ? '?ref=' . $ref : ''));
    exit();
}

// Guest Quick Registration Action
if ($start == 1 && !$uid) {
    $idRef = ($ref >= 1) ? $ref : 0;
    $rou = rand(100000, 999999);
    $rous = (string)rand(100000, 999999);

    $passwordHash = hashPassword($rous);
    $hash = md5(md5((string)$rou));
    $heroLogin = 'Knight_' . $rou;
    $ip = checking($_SERVER['REMOTE_ADDR'] ?? '');

    qry("INSERT INTO `users` SET
        `login` = ?,
        `password` = ?,
        `hash_password` = ?,
        `time_reg` = ?,
        `time_on` = ?,
        `ip` = ?,
        `class` = ?,
        `sex` = ?,
        `start` = ?,
        `ref` = ?",
        array(
            $heroLogin,
            $passwordHash,
            $hash,
            time(),
            time(),
            $ip,
            1,
            1,
            1,
            $idRef
        )
    );

    $uid = (int)$BaseConnect->lastInsertId();
    UserEnter($uid);
    unset($_SESSION['u']);
    header("Location: /?r=" . $r);
    exit();
}

// User Login Action
if ($login == 1 && isset($_GET['enter'])) {
    $loginInput = checking($_POST['login'] ?? '');
    $passInput  = checking($_POST['password'] ?? '');

    $quser = fch("SELECT * FROM `users` WHERE `login` = ? LIMIT 1", array($loginInput));

    if ($quser && verifyPassword($passInput, $quser['password'])) {
        upgradePasswordIfNeeded($quser['id'], $passInput, $quser['password']);
        UserEnter($quser['id']);
        header("Location: /?r=" . $r);
        exit();
    } else {
        err("Invalid Hero Name or Password");
        header("Location: /?login=1&r=" . $r);
        exit();
    }
}

// Password Reset Confirmation Action
if (isset($_GET['id']) && isset($_GET['hash']) && isset($_GET['enter'])) {
    $id = number($_GET['id']);
    $hash = checking($_GET['hash']);
    $user_count = fch("SELECT * FROM `users` WHERE `id` = ? LIMIT 1", array($id));

    if (!$user_count || $user_count['hash_password'] != $hash) {
        header('Location: ?r=' . $r);
        exit();
    }

    $newPassword = checking($_POST['password'] ?? '');
    if (empty($newPassword)) {
        err("Password field cannot be empty!");
        header('Location: ?id=' . $id . '&hash=' . $hash . '&r=' . $r);
        exit();
    } elseif (mb_strlen($newPassword) < 3 || mb_strlen($newPassword) > 32) {
        err("Password must be between 3 and 32 characters!");
        header('Location: ?id=' . $id . '&hash=' . $hash . '&r=' . $r);
        exit();
    } else {
        $rou = rand(100000, 999999);
        $newHash = md5(md5((string)$rou));
        $newPasswordHash = hashPassword($newPassword);

        qry("UPDATE `users` SET `password` = ?, `hash_password` = ? WHERE `id` = ? LIMIT 1", array($newPasswordHash, $newHash, $id));
        UserEnter($id);
        msg("Password updated successfully!");
        header('Location: /');
        exit();
    }
}

// Password Recovery Request Action
if ($password == 1 && isset($_GET['enter'])) {
    $loginInput = checking($_POST['login'] ?? '');
    $login_count = fch("SELECT * FROM `users` WHERE `login` = ? LIMIT 1", array($loginInput));

    if (!$login_count) {
        err("Hero not found");
    } elseif (empty($login_count['email'])) {
        err("Hero is not linked to an email address");
    } else {
        $rou = rand(100000, 999999);
        qry("UPDATE `users` SET `hash_password` = ? WHERE `login` = ? LIMIT 1", array(md5((string)$rou), $loginInput));

        $msg = "Password recovery for Kingdom of Lyonesse.\n\nHero: " . $loginInput . "\nClick the link to reset your password:\n" . BASE_URL . "/?id=" . $login_count['id'] . "&hash=" . md5((string)$rou) . "\n\nIf you did not request this, please ignore this email.\n--\nKingdom of Lyonesse Administration";
        $subject = 'Password Recovery - Kingdom of Lyonesse';
        $fromHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
        @mail($login_count['email'], $subject, $msg, "From: admin@" . $fromHost);
        msg('Password reset link has been sent to your email');
        header('Location: ?password=1&r=' . $r);
        exit();
    }
    header('Location: ?password=1&r=' . $r);
    exit();
}

// ---------------------------------------------------------------------
// VIEW RENDERING
// ---------------------------------------------------------------------

if ($agreee == 1) {
    head("Terms & User Agreement", $uid);
    require_once __DIR__ . '/about/agreee.php';
    foot($uid);
    exit();
}

if ($help == 1) {
    head("How The Mystery Unfolds", $uid);
    require_once __DIR__ . '/about/help.php';
    foot($uid);
    exit();
}

if ($rules == 1) {
    head("Game Rules", $uid);
    require_once __DIR__ . '/about/rules.php';
    foot($uid);
    exit();
}

if (!$uid) {
    $gameLanding = $login != 1 && $password != 1 && !(isset($_GET['id']) && isset($_GET['hash']));
    head("A MMORPG Browser Game", 0, $gameLanding);
    $logoStylesheet = file_get_contents(__DIR__ . '/style/logo-preview.css');
    if ($logoStylesheet === false) {
        throw new RuntimeException('Unable to load the logo stylesheet.');
    }
    $dragonSetting = fch(
        "SELECT `setting_value` FROM `site_settings` WHERE `setting_key` = ? LIMIT 1",
        array('landing_dragon_enabled')
    );
?>
<style><?php echo $logoStylesheet; ?></style>
<style>
    .landing-content {
        gap: 8px;
    }

    .landing-content > .enter_button {
        width: min(100%, 270px);
        height: 48px;
    }

    .logo-art-slot {
        position: relative;
        display: inline-block;
        width: 85%;
        aspect-ratio: 320 / 213;
        vertical-align: baseline;
    }

    .logo-art-slot .css-logo {
        position: absolute;
        top: 0;
        left: 0;
        width: 100%;
        transform: scaleY(0.85);
        transform-origin: top;
    }

    .landing-content > .landing-links {
        display: flex;
        flex-direction: column;
        justify-content: center;
        gap: 4px;
        width: min(100%, 270px);
        height: auto;
        min-height: 64px;
        margin: 40px 0 0;
        padding: 8px 16px;
        font-size: clamp(0.85rem, 3.5vw, 1rem);
        line-height: 1.2;
        border: 4px solid transparent;
        border-radius: 0;
    }

    .landing-content > .landing-links:hover,
    .landing-content > .landing-links:active {
        filter: none;
        transform: none;
    }

    .landing-content .landing-help {
        margin: 0;
        font: inherit;
    }

    .landing-content .landing-help a {
        color: #fff;
    }

    .landing-content .landing-help a:hover {
        color: #ff0000;
    }
</style>
<div class="landing-content">
    <?php if (($dragonSetting['setting_value'] ?? '1') === '1') { ?>
    <div class="dragon-sky" aria-hidden="true">
        <div class="dragon-container">
            <svg class="dragon-svg" viewBox="0 0 400 200" xmlns="http://www.w3.org/2000/svg" focusable="false">
                <g transform="translate(97 0) scale(0.5 1)">
                    <path class="dragon-wing-back" d="M194,122 C188,94 176,70 160,49 L176,59 L179,39 L193,61 L203,43 L205,67 L220,59 L213,77 L205,99 L202,121 Z" />
                    <path class="dragon-body" d="
                        M48,124 Q72,121 96,123 Q126,129 153,124
                        Q174,114 194,121 Q218,124 231,108
                        Q239,97 247,86 Q250,81 259,82 L282,82
                        Q291,83 302,86 L302,90 Q298,92 292,91
                        Q286,95 280,96 Q260,97 247,99 Q238,109 233,117
                        Q231,123 227,128 L231,143 L241,149 L227,149
                        L219,133 Q202,143 184,138 L173,154 L181,160
                        L167,159 L157,165 L161,150 L170,134
                        Q145,138 121,132 Q93,125 76,125 Q60,125 48,124 Z" />
                    <path class="dragon-highlight" d="M75,124 Q83,119 91,123 M101,126 Q109,120 117,126 M128,130 Q136,123 144,128 M254,84 Q268,80 283,84 M261,95 Q274,91 288,91" />
                    <g transform="translate(-8 0)">
                        <path class="dragon-horns" d="M268,83 L264,75 L271,81 L274,74 L277,83 Z" />
                        <circle class="dragon-eye" cx="276" cy="85" r="1.1" />
                        <g transform="translate(7 0)">
                            <g class="dragon-fire-breath">
                                <path class="dragon-flame-outer" d="M303,85 C329,78 356,74 389,77 C430,79 482,84 555,81 C520,87 527,90 551,95 C491,94 438,92 390,97 C353,100 326,94 303,91 Z" />
                                <path class="dragon-flame-inner" d="M303,86 C335,84 360,81 395,82 C438,84 486,88 532,86 C496,89 448,90 400,91 C360,92 329,89 303,88 Z" />
                            </g>
                        </g>
                    </g>
                    <path class="dragon-wing-front" d="M194,124 C187,92 175,54 155,28 L175,43 L179,17 L195,44 L207,19 L208,49 L228,37 L218,61 L239,57 L225,75 L214,99 L204,123 Z" />
                </g>
            </svg>
        </div>
    </div>
    <?php } ?>
    <div class="logo">
        <div class="logo-art-slot">
            <div class="css-logo" role="img" aria-label="Kingdom of Lyonesse, with a red dragon above gold lettering">
                <div class="dragon" aria-hidden="true">
                    <div class="wing wing-left"></div>
                    <div class="wing wing-right"></div>
                    <div class="wing-spine-tip wing-spine-tip-left"></div>
                    <div class="wing-spine-tip wing-spine-tip-right"></div>
                    <div class="tail"></div>
                    <div class="dragon-body"></div>
                    <div class="dragon-back-spines"></div>
                    <div class="dragon-neck"></div>
                    <div class="dragon-spines"></div>
                    <div class="dragon-chest"></div>
                    <div class="dragon-shoulder"></div>
                    <div class="dragon-leg dragon-leg-back"></div>
                    <div class="dragon-leg dragon-leg-front"></div>
                    <div class="dragon-leg dragon-leg-middle"></div>
                    <div class="dragon-head">
                        <span class="dragon-horn"></span>
                        <span class="dragon-eye"></span>
                        <span class="dragon-mouth"></span>
                        <span class="dragon-jaw"></span>
                        <span class="dragon-snout"></span>
                        <span class="dragon-snort"></span>
                    </div>
                </div>
                <div class="wordmark" aria-hidden="true">
                    <span class="kingdom">KINGDOM</span>
                    <span class="of">OF</span>
                    <span class="lyonesse">LYONESSE</span>
                    <span class="crest"></span>
                </div>
            </div>
        </div>
    </div>
    <a class="enter_button" href="/?start=1">Play As Guest</a>
    <div class="enter_button landing-links">
        <div>Got An Account - <a href="/?login=1" id="landing-login-button" class="landing-login-button">Login!</a></div>
        <h1 class="landing-help">
            <a href="/index.php?help=1">Kingdom Of Lyoness Story</a>
        </h1>
    </div>
</div>
<div class="cntr">

<?php
if ($login == 1) {
    echo logs();
?>
<div class="title cntr"><span class="color">Hero Login</span></div>
<div class="hrs"></div>
<form class="login-form" action="?login=1&enter&r=<?php echo $r; ?>" method="post">
    Hero Name:<br />
    <input type="text" name="login" maxlength="20" value="" required placeholder="Enter hero name..." /><br /><br />
    Password:<br />
    <input type="password" name="password" maxlength="32" value="" required placeholder="Enter password..." /><br /><br />
    <input class="title cntr" type="submit" value="Login" /><br /><br />
    <a class="a" href="/?password=1"><u>Forgot Password?</u></a><br />
    <a class="a" href="/?start=1"><u>New Hero Registration</u></a>
</form>
</div>
<?php
    foot(0);
    exit();
}

if (isset($_GET['id']) && isset($_GET['hash'])) {
    $id = number($_GET['id']);
    $hash = checking($_GET['hash']);
?>
<div class="tophead cntr">
    <div class="title cntr"><span class="color">Set New Password</span></div>
    <div class="hrs"></div>
    <form action="?id=<?php echo $id; ?>&hash=<?php echo $hash; ?>&enter&r=<?php echo $r; ?>" method="post">
        New Password:<br><input type="password" name="password" required minlength="3" maxlength="32"><br><br>
        <input type="submit" value="Save Password">
    </form>
</div>
</div>
<?php
    foot(0);
    exit();
}

if ($password == 1) {
?>
<div class="tophead cntr"><span class="orange"><font size="3"><b>Password Recovery</b></font></span></div>
<div class="tophead cntr">
<form action="?password=1&enter&r=<?php echo $r; ?>" method="post">
    Hero Name:<br><input type="text" name="login" required placeholder="Enter your hero name..."><br><br>
    <input name="add" type="submit" value="Send Recovery Link">
    <div class="password-recovery-links">
        <a href="/?login=1"><u>Already have a hero? Log In</u></a>
        <a href="/?start=1"><u>No hero yet? Start Game</u></a>
        <a href="/?agreee=1"><u>Terms & Agreement</u></a>
    </div>
</form>
</div>
</div>
<?php
    foot(0);
    exit();
}
?>
</div>
<?php
    foot(0);
    exit();
} else {
    $tutorialStep = (int)($user['start'] ?? 1);
    if ($tutorialStep <= 9 && $tutorialStep != 7 && number($_GET['go'] ?? 0) == 1) {
        qry("UPDATE `users` SET `start` = `start` + ? WHERE `id` = ? LIMIT 1", array(1, $uid));
        header('Location: /');
        exit();
    }

    if ($tutorialStep == 7 && isset($_GET['sex'])) {
        $gsex = (($user['sex'] ?? '1') == '1') ? '2' : '1';
        qry("UPDATE `users` SET `sex` = ? WHERE `id` = ? LIMIT 1", array($gsex, $uid));
        header('Location: /');
        exit();
    }

    if ($tutorialStep == 7 && isset($_GET['form'])) {
        $loginInput = checking($_POST['login'] ?? '');
        $faction = factionId($_POST['faction'] ?? null);
        $err = false;

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($_POST['csrf_token'] ?? null)
            || !isset($_SESSION['faction_csrf']) || !hash_equals($_SESSION['faction_csrf'], $_POST['csrf_token'])) {
            err2("Your session has expired. Please try again.");
            $err = true;
        }
        if (!$faction) {
            err2("Choose a faction before continuing.");
            $err = true;
        }
        if (mb_strlen($loginInput) < 3 || mb_strlen($loginInput) > 20) {
            err2("Hero name must be between 3 and 20 characters");
            $err = true;
        } else {
            $search1 = fch("SELECT * FROM `users` WHERE `login` = ? AND `id` != ? LIMIT 1", array($loginInput, $uid));
            if ($search1) {
                err2("Hero name is already taken");
                $err = true;
            }
        }

        if ($err === false) {
            qry("UPDATE `users` SET `login` = ?, `faction` = ?, `save` = ?, `start` = `start` + ? WHERE `id` = ? AND `start` = 7 LIMIT 1", array($loginInput, $faction, 1, 1, $uid));
        }

        header('Location: /');
        exit();
    }

    $pageTitle = match ($tutorialStep) {
        1 => 'First Memory',
        2 => 'First Encounter',
        3 => 'Battle With The Dragon',
        4 => 'Onboarding With Elaine',
        5 => 'Onboarding With Elaine Two',
        6 => 'Onboarding With Elaine Three',
        7 => 'Onboarding With Elaine Four',
        8 => 'Onboarding With Elaine Five',
        9 => 'Onboarding With Elaine Three',
        default => 'The Town Square',
    };
    head($pageTitle, $uid);

    // Step 1: Tutorial onboarding
    if (($user['start'] ?? 1) <= 3) {
        require_once __DIR__ . '/templates/start.php';
    } elseif (($user['start'] ?? 1) >= 4 && ($user['start'] ?? 1) <= 9) { // Step 2: Advanced tutorial
        require_once __DIR__ . '/templates/start2.php';
        foot($uid);
    } else { // Main Game Hub
        require_once __DIR__ . '/templates/index.php';
        foot($uid);
    }
}
?>
