<?php
$location = true;
require_once __DIR__ . "/core/func.php";

if (($user['save'] ?? 0) >= 2) {
    header('Location: /');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' || isset($_GET['form'])) {
    if (!empty($_POST)) {
        $password = checking($_POST['password'] ?? '');
        $email    = checking($_POST['email'] ?? '');
        $err      = false;

        if (mb_strlen($password) < 3 || mb_strlen($password) > 32) {
            err("Password must be between 3 and 32 characters");
            $err = true;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            err("Please enter a valid email address");
            $err = true;
        } else {
            $search4 = fch("SELECT * FROM `users` WHERE `email` = ? AND `id` != ? LIMIT 1", array($email, $uid));
            if ($search4) {
                err("<p>This email address is already registered to another hero</p>");
                $err = true;
            }
        }

        if ($err === false) {
            $passwordHash = hashPassword($password);
            $rou = rand(100000, 999999);
            $hash = md5(md5((string)$rou));

            // Grant 20 gold coins, 10 rubies, and 3 VIP days
            qry("UPDATE `users` SET `password` = ?, `hash_password` = ?, `email` = ?, `save` = 2, `silver` = `silver` + 20, `gold` = `gold` + 10, `premium` = 2, `premium_time` = ? WHERE `id` = ? LIMIT 1",
                array($passwordHash, $hash, $email, time() + 3 * 86400, $uid));

            UserEnter($uid);
            unset($_SESSION['u']);
            msg("<p>Hero account saved, received +20 Gold Coins, 10 Rubies and VIP bonus (3 VIP Days).</p>");
            header("Location: /");
            exit();
        }

        header("Location: /save.php");
        exit();
    }
}

head("Save Hero Account", $uid);
?>

<div class="tophead cntr">
    <div class="title cntr"><span class="color">Link & Protect Hero Account</span></div>
    <small><font color="#a4b0be"><p>Save your progress, get an instant <b>+20 Gold Coins</b>, <b>10 Rubies</b>, and <b>3 VIP Days</b>!</p></font></small>
    <p>Saving creates an account you can come back and use anytime.</p>
    <p>Not saving here means should you return it will be as a GUEST.</p>
    <div class="hrs"></div>

    <form method="post" action="?form">
        Password:<br>
        <input class="cntr" type="password" name="password" required minlength="3" maxlength="32" placeholder="Choose a password">
        <br><br>
        E-mail:<br>
        <input class="cntr" type="email" name="email" required placeholder="your.email@domain.com">
        <br>
        <div class="hrs"></div>
        <input type="submit" value="Save & Claim The Bonus">
    </form>
    <a href="/index.php?exit=1" class="button">No Thanks - Log Me Out</a>
    <br><small><p>Without saving, you may not be able to recover this hero.</p></small>
</div>

<?php
foot($uid);
?>
