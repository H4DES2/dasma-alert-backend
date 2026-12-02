<?php
if (session_status() === PHP_SESSION_NONE) { session_start(); }
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/EmailService.php';

$action = $_POST['action'] ?? '';

// --- STEP 1: REQUEST OTP ---
if ($action === 'request_otp') {
    $first_name   = trim($_POST['first_name'] ?? '');
    $last_name    = trim($_POST['last_name'] ?? '');
    $username     = trim($_POST['username'] ?? '');
    $email        = trim($_POST['email'] ?? '');
    $phone_number = trim($_POST['phone_number'] ?? '');
    $password     = $_POST['password'] ?? '';

    if (empty($first_name) || empty($last_name) || empty($username) || empty($email) || empty($phone_number) || empty($password)) {
        die("Please complete all required fields.");
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        die("Invalid email format.");
    }

    if (strlen($password) < 8) {
        die("Password must be at least 8 characters long.");
    }

    // Check if username or email is already registered
    $check_stmt = $pdo->prepare("SELECT id FROM users WHERE lower(username) = lower(?) OR lower(email) = lower(?) LIMIT 1");
    $check_stmt->execute([$username, $email]);
    if ($check_stmt->fetchColumn()) {
        die("Username or Email is already registered.");
    }

    // 6-Character Cryptographically Secure Alphanumeric OTP
    $otp = strtoupper(bin2hex(random_bytes(3)));

    $_SESSION['pending_signup'] = [
        'first_name'   => $first_name,
        'last_name'    => $last_name,
        'username'     => $username,
        'email'        => $email,
        'phone_number' => $phone_number,
        'password'     => password_hash($password, PASSWORD_DEFAULT),
        'otp'          => $otp,
        'otp_expires'  => time() + 300, // 5-minute expiry
        'otp_attempts' => 0
    ];

    /** @var \EmailService $emailService */
    $emailService = new \EmailService();
    $sent = $emailService->sendSignupOTP($email, $otp);
    if ($sent === true) {
        echo "otp_sent";
    } else {
        echo "SMTP Error: " . (string)$sent;
    }
    exit();
}

// --- STEP 2: VERIFY OTP & CREATE ACCOUNT ---
if ($action === 'verify_otp') {
    $user_otp = strtoupper(trim($_POST['otp'] ?? ''));

    if (!isset($_SESSION['pending_signup'])) {
        die("Session expired. Please refresh and try again.");
    }

    $pending = &$_SESSION['pending_signup'];

    // Check OTP expiry
    if (time() > $pending['otp_expires']) {
        unset($_SESSION['pending_signup']);
        die("OTP expired. Please request a new code.");
    }

    // Max 5 attempts lockout
    if ($pending['otp_attempts'] >= 5) {
        unset($_SESSION['pending_signup']);
        die("Too many attempts. Please start registration again.");
    }

    $pending['otp_attempts']++;

    // Timing-safe OTP comparison
    if (!hash_equals($pending['otp'], $user_otp)) {
        $remaining = 5 - $pending['otp_attempts'];
        die("Invalid code. {$remaining} attempt(s) remaining.");
    }

    // OTP valid – insert user
    $data   = $pending;
    $role   = 'user';
    $status = 'pending';

    try {
        $stmt = $pdo->prepare("INSERT INTO users (username, email, password, role, status, first_name, last_name) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id");
        $stmt->execute([
            $data['username'],
            $data['email'],
            $data['password'],
            $role,
            $status,
            $data['first_name'],
            $data['last_name']
        ]);
        $new_user_id = (int)$stmt->fetchColumn();

        $profile_stmt = $pdo->prepare("INSERT INTO user_profiles (user_id, phone_number, theme, font_size, sound_alert) VALUES (?, ?, 'light', '16px', 1)");
        $profile_stmt->execute([$new_user_id, $data['phone_number']]);

        unset($_SESSION['pending_signup']);
        echo "account_created";
    } catch (Throwable $e) {
        echo "db_error: " . $e->getMessage();
    }
    exit();
}

echo "invalid_action";