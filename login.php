<?php
session_start();
require_once 'includes/db.php';
require_once 'includes/password.php';
require_once 'includes/otp.php';

const MAX_LOGIN_ATTEMPTS = 4;
db_ensure_login_lock();

$error = null;

// Show session-kicked message
$reason = $_GET['reason'] ?? '';

// Handle "Forgot Password?": look up by username, send OTP to that account's email
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lookup_username'])) {
    header('Content-Type: application/json');
    $lookupUsername = trim($_POST['username'] ?? '');
    if ($lookupUsername === '') { echo json_encode(['success' => false, 'message' => 'Please enter your username first.']); exit; }
    $lookupUser = db_select_one('users', 'username = ?', [$lookupUsername]);
    if (!$lookupUser) { echo json_encode(['success' => false, 'message' => 'No account found for that username.']); exit; }
    $email = trim($lookupUser['email'] ?? '');
    if ($email === '') { echo json_encode(['success' => false, 'message' => 'No email on this account.']); exit; }

    $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $_SESSION['password_reset'] = [
        'username' => $lookupUsername,
        'otp'      => $otp,
        'expires'  => time() + OTP_TTL_SECONDS,
    ];

    $pass = getenv('SMTP_PASS') ?: '';
    $brevoKey = getenv('BREVO_API_KEY') ?: '';

    if ($brevoKey !== '') {
        $from = getenv('BREVO_FROM') ?: 'pderalss@gmail.com';
        $payload = json_encode([
            'sender' => ['email' => $from],
            'to' => [['email' => $email]],
            'subject' => 'Your OTP Code',
            'textContent' => "Your OTP code is: {$otp}\nIt expires in " . OTP_TTL_SECONDS . " seconds.",
        ]);
        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'api-key: ' . $brevoKey,
            'Content-Type: application/json',
        ]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $res = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false || $http < 200 || $http >= 300) {
            echo json_encode(['success' => false, 'message' => 'Email failed: ' . ($err ?: $res)]); exit;
        }
    } elseif ($pass !== '') {
        // fallback if someone sets SMTP_PASS & re-adds PHPMailer
        echo json_encode(['success' => false, 'message' => 'SMTP path unavailable. Set BREVO_API_KEY.']); exit;
    } else {
        echo json_encode(['success' => false, 'message' => 'No email provider configured. Set BREVO_API_KEY in environment.']); exit;
    }

    $parts  = explode('@', $email);
    $local  = $parts[0] ?? '';
    $domain = $parts[1] ?? '';
    $masked = (strlen($local) > 1 ? $local[0] . str_repeat('*', strlen($local) - 1) : $local) . '@' . $domain;
    echo json_encode(['success' => true, 'masked_email' => $masked, 'expires_in' => OTP_TTL_SECONDS]);
    exit;
}

// Handle OTP verification only (no password change yet)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_otp'])) {
    header('Content-Type: application/json');
    $username = trim($_POST['username'] ?? '');
    $otp      = trim($_POST['otp_code'] ?? '');

    $reset = $_SESSION['password_reset'] ?? null;
    if (!$reset || $reset['username'] !== $username || time() > $reset['expires']) {
        unset($_SESSION['password_reset']); // an expired code can never be used again
        echo json_encode(['success' => false, 'expired' => true, 'message' => 'OTP expired. Click "Resend code" to get a new one.']); exit;
    }
    if (!hash_equals((string) $reset['otp'], $otp)) { echo json_encode(['success' => false, 'message' => 'Invalid OTP code.']); exit; }
    unset($_SESSION['password_reset']); // single use

    $_SESSION['otp_verified_for'] = $username;
    echo json_encode(['success' => true, 'message' => 'OTP verified. Now enter a new password.']);
    exit;
}

// Handle password reset after OTP verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_password'])) {
    header('Content-Type: application/json');
    $username = trim($_POST['username'] ?? '');
    $newPass  = $_POST['new_password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    if (($_SESSION['otp_verified_for'] ?? '') !== $username) {
        echo json_encode(['success' => false, 'message' => 'Verify OTP first.']); exit;
    }
    if ($newPass === '' || $newPass !== $confirm) { echo json_encode(['success' => false, 'message' => 'Passwords do not match.']); exit; }
    if ($policyErr = password_policy_error($newPass)) { echo json_encode(['success' => false, 'message' => $policyErr]); exit; }

    $affected = db_update('users', ['password' => password_hash($newPass, PASSWORD_DEFAULT), 'failed_attempts' => 0], 'username = ?', [$username]);
    unset($_SESSION['password_reset'], $_SESSION['otp_verified_for']);
    if ($affected < 1) { echo json_encode(['success' => false, 'message' => 'Failed to update password.']); exit; }
    echo json_encode(['success' => true, 'message' => 'Password updated. You can now log in.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['lookup_username'])) {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $user = db_select_one('users', 'username = ?', [$username]);
    $lockedMsg = 'Too many failed attempts. This account is locked - use "Forgot Password?" to reset your password.';

    if ($user && (int) ($user['failed_attempts'] ?? 0) >= MAX_LOGIN_ATTEMPTS) {
        // Locked: even the correct password is refused until the password is reset via OTP.
        $error = $lockedMsg;
    } elseif ($user && password_verify($password, $user['password'])) {
        // Generate a unique session token and store it in the DB
        // This invalidates any existing session for this account (single-session enforcement)
        $token = bin2hex(random_bytes(32));
        db_update('users', ['session_token' => $token, 'failed_attempts' => 0], 'user_id = ?', [$user['user_id']]);

        $_SESSION['user'] = [
            'id'   => $user['user_id'],
            'name' => trim($user['first_name'] . ' ' . $user['last_name']),
            'role' => $user['role'],
        ];
        $_SESSION['session_token'] = $token;

        require_once 'includes/access.php';
        $home = ROLE_HOME[$user['role']] ?? 'login.php';
        header('Location: ' . $home);
        exit;
    }

    if (!$error) {
        $error = 'Invalid username or password.';
        if ($user) {
            $n = (int) db_query('UPDATE users SET failed_attempts = failed_attempts + 1 WHERE user_id = ? RETURNING failed_attempts', [$user['user_id']])->fetchColumn();
            $error = $n >= MAX_LOGIN_ATTEMPTS
                ? $lockedMsg
                : 'Invalid username or password. ' . (MAX_LOGIN_ATTEMPTS - $n) . ' attempt' . (MAX_LOGIN_ATTEMPTS - $n === 1 ? '' : 's') . ' left.';
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Login - PDERALSS Portal</title>
    <script>
        // Apply the saved theme before first paint (no flash). Dark is the default;
        // the OS colour-scheme preference is intentionally ignored.
        (function () {
            var t = 'dark';
            try { if (localStorage.getItem('theme') === 'light') t = 'light'; } catch (e) {}
            document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <link rel="icon" type="image/svg+xml" href="assets/logo.svg">
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<div class="login-page auth">
    <!-- Brand side: logo, system title and tagline live apart from the form -->
    <section class="auth-brand" aria-label="About PDERALSS">
        <div class="auth-brand-inner">
            <div class="auth-logo">
                <span class="auth-logo-halo" aria-hidden="true"></span>
                <img src="assets/logo-white.svg" alt="PDERALSS logo" width="113" height="128">
            </div>
            <h1 class="auth-title">Post-Disaster Evacuation Resource Allocation and Logistics Scheduling System</h1>
            <p class="auth-tagline">Secure access for emergency response teams, resource coordinators, and logistics operators.</p>
        </div>
    </section>

    <!-- Form side -->
    <main class="auth-panel">
        <div class="login-card">
            <h2 class="auth-form-title">Sign in</h2>
            <p class="auth-form-sub">Enter your account details to continue.</p>

            <?php if ($reason === 'session'): ?>
                <div class="alert alert-warning mb" data-inline>This account was logged in from another device. Please log in again.</div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert alert-danger mb" data-inline><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="post">
                <div class="field mb">
                    <label for="loginUsername">Username</label>
                    <input id="loginUsername" name="username" type="text" placeholder="Enter your username" autocomplete="username" required>
                </div>
                <div class="field mb">
                    <label for="loginPassword">Password</label>
                    <input id="loginPassword" type="password" name="password" placeholder="Enter your password" autocomplete="current-password" required>
                </div>
                <button class="btn btn-primary btn-block">Login</button>
            </form>

            <p class="mini mt" style="text-align:center">
                <a href="#" onclick="event.preventDefault(); openModal('forgotPasswordModal')">Forgot Password?</a>
            </p>
        </div>
    </main>

    <!-- Forgot Password modal -->
    <div id="forgotPasswordModal" class="modal">
        <div class="modal-box">
            <div class="modal-head">
                <h2>Forgot Password</h2>
                <button class="icon-btn" onclick="closeModal('forgotPasswordModal')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <p class="mini mb">We'll send a code to the email on the username you entered.</p>
            <form onsubmit="event.preventDefault(); requestOtp()">
<button type="submit" id="sendOtpBtn" class="btn btn-primary">Send OTP</button>
            </form>
        </div>
    </div>

    <!-- Enter OTP modal -->
    <div id="otpModal" class="modal">
        <div class="modal-box">
            <div class="modal-head">
                <h2>Enter OTP</h2>
                <button class="icon-btn" onclick="closeModal('otpModal')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <p class="mini mb">We sent a 6-digit code to <b id="otpEmailDisplay"></b>.</p>
            <form id="verifyOtpForm" onsubmit="event.preventDefault(); verifyOtp()">
                <div class="field mb">
                    <label>OTP Code</label>
                    <input type="text" id="otpCode" name="otp_code" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" autocomplete="one-time-code" placeholder="Enter 6-digit code" required>
                </div>
                <div class="otp-timer-row mb">
                    <span class="otp-timer" id="otpTimer" role="timer" aria-live="off">Expires in <b>0:45</b></span>
                    <button type="button" class="otp-resend" id="otpResendBtn" onclick="resendOtp()" hidden>Resend code</button>
                </div>
                <button type="submit" class="btn btn-primary" id="verifyOtpBtn">Verify OTP</button>
            </form>
        </div>
    </div>

    <!-- Reset password modal -->
    <div id="resetPasswordModal" class="modal">
        <div class="modal-box">
            <div class="modal-head">
                <h2>Reset Password</h2>
                <button class="icon-btn" onclick="closeModal('resetPasswordModal')" aria-label="Close"><svg class="ui-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
            </div>
            <p class="mini mb">OTP verified. Enter your new password.</p>
            <p class="mini mb">Must be <?= PASSWORD_POLICY_HINT ?></p>
            <form onsubmit="event.preventDefault(); resetPassword()">
                <div class="field mb">
                    <label>New Password</label>
                    <input type="password" id="otpNewPass" placeholder="Enter new password" required>
                </div>
                <div class="field mb">
                    <label>Confirm Password</label>
                    <input type="password" id="otpConfirmPass" placeholder="Confirm new password" required>
                </div>
                <button type="submit" class="btn btn-primary">Reset Password</button>
            </form>
        </div>
    </div>
</div>
<script src="assets/app.js"></script>
<script>
function verifyOtp() {
    const forgotField = document.getElementById('forgotUsername');
    const loginField = document.querySelector('form [name="username"]');
    const username = (forgotField && forgotField.value.trim()) ? forgotField.value.trim() : (loginField ? loginField.value.trim() : '');
    const otp = document.getElementById('otpCode').value.trim();
    const body = 'verify_otp=1&username=' + encodeURIComponent(username) + '&otp_code=' + encodeURIComponent(otp);
    fetch('login.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                getOtpCountdown().stop();
                closeModal('otpModal');
                openModal('resetPasswordModal');
            } else {
                if (data.expired) otpExpireNow();
                alert(data.message || 'Invalid OTP.');
            }
        })
        .catch(() => alert('Something went wrong.'));
}

function resetPassword() {
    const forgotField = document.getElementById('forgotUsername');
    const loginField = document.querySelector('form [name="username"]');
    const username = (forgotField && forgotField.value.trim()) ? forgotField.value.trim() : (loginField ? loginField.value.trim() : '');
    const newPass = document.getElementById('otpNewPass').value;
    const confirm = document.getElementById('otpConfirmPass').value;
    const body = 'reset_password=1&username=' + encodeURIComponent(username) +
                '&new_password=' + encodeURIComponent(newPass) + '&confirm_password=' + encodeURIComponent(confirm);
    fetch('login.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                alert(data.message);
                closeModal('otpModal'); closeModal('forgotPasswordModal');
            } else {
                alert(data.message || 'Reset failed.');
            }
        })
        .catch(() => alert('Something went wrong.'));
}
</script>
</body>
</html>
