<?php
/**
 * Login with password hashing, CSRF protection, throttling, and secure sessions.
 */

// Set cookie flags before creating the session cookie.
ini_set('session.cookie_httponly', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.cookie_samesite', 'Lax');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    ini_set('session.cookie_secure', '1');
}
session_start();

// If user is already logged in, redirect to dashboard
if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

require_once 'config/database.php';
require_once 'security_config.php';
require_once 'includes/PermissionManager.php'; // Included here for use in redirect logic

// Initialize security manager
$security = new SecurityManager($db);

// Generate CSRF token
$csrf_token = $security->generateCSRFToken();

$error_message = '';
$is_credentials_error = false;
$success_message = '';

// Check for timeout message
if (isset($_GET['timeout'])) {
    $error_message = 'تم تسجيل الخروج تلقائياً بسبب عدم النشاط (30 دقيقة)';
}

// Rate limiting helper functions
function checkRateLimit($db, $username, $ip_address) {
    $stmt = $db->prepare("SELECT
        SUM(username = ?) AS account_attempts,
        SUM(ip_address = ?) AS network_attempts
        FROM failed_login_attempts
        WHERE attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $stmt->execute([$username, $ip_address]);
    $result = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    // Account throttle blocks targeted guessing; the higher network threshold
    // slows distributed username guessing without locking a shared office out
    // after a few mistakes.
    return (int)($result['account_attempts'] ?? 0) < 5 && (int)($result['network_attempts'] ?? 0) < 50;
}

function logFailedAttempt($db, $username, $ip_address, $user_agent) {
    $stmt = $db->prepare("
        INSERT INTO failed_login_attempts (username, ip_address, user_agent)
        VALUES (?, ?, ?)
    ");
    $stmt->execute([$username, $ip_address, $user_agent]);
}

function getClientIP() {
    // Forwarded headers are user-controlled unless the application explicitly
    // trusts a configured reverse proxy, so use the connection address here.
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    try {
        // CSRF Protection
        $csrf_token_post = $_POST['csrf_token'] ?? '';
        if (!$security->validateCSRFToken($csrf_token_post)) {
            throw new Exception('رمز الأمان غير صحيح. يرجى تحديث الصفحة والمحاولة مرة أخرى.');
        }
        
        // Sanitize inputs (XSS Protection)
        $username = $security->sanitizeInput($_POST['username'] ?? '', 'string');
        $password = $_POST['password'] ?? '';
        $remember_me = isset($_POST['remember_me']);
        
        if (empty($username) || empty($password)) {
            throw new Exception('يرجى إدخال اسم المستخدم وكلمة المرور');
        }
        
        // Rate limiting check
        $ip_address = getClientIP();
        if (!checkRateLimit($db, $username, $ip_address)) {
            throw new Exception('تم تجاوز عدد محاولات تسجيل الدخول. يرجى المحاولة بعد 15 دقيقة.');
        }
        
        // SQL Injection Protection - Using prepared statements
        $stmt = $db->prepare("
            SELECT id, username, password, full_name, email, phone, role, is_admin, is_active 
            FROM users 
            WHERE (username = ? OR email = ?)
        ");
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user || (int)$user['is_active'] !== 1 || !password_verify($password, $user['password'])) {
            // Log failed attempt
            logFailedAttempt($db, $username, $ip_address, $_SERVER['HTTP_USER_AGENT'] ?? '');
            
            // Log security event
            $security->logSecurityEvent('login_failed', [
                'username' => $username,
                'ip' => $ip_address
            ]);
            
            throw new Exception('اسم المستخدم أو كلمة المرور غير صحيحة');
        }
        
        // Clear failed attempts on successful login
        $db->prepare("DELETE FROM failed_login_attempts WHERE username = ?")
           ->execute([$username]);
        
        // Regenerate session ID (Session Hijacking Protection)
        session_regenerate_id(true);
        
        // Set session variables
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['full_name'] = $user['full_name'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['email'] = $user['email'] ?? '';
        $_SESSION['phone'] = $user['phone'] ?? '';
        $_SESSION['is_admin'] = $user['is_admin'];
        $_SESSION['login_time'] = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $_SESSION['ip_address'] = $ip_address;
        
        // Create authentication token (120-minute expiration)
        if ($remember_me) {
            $token = $security->createAuthToken($user['id']);
            if ($token) {
                setcookie('auth_token', $token, time() + (120 * 60), '/', '', true, true);
            }
        }
        
        // Log successful login
        $security->logSession($user['id'], 'login');
        
        // Update last login time
        $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")
           ->execute([$user['id']]);
        
        // --- START EDITED REDIRECT LOGIC ---
        
        // Permission-based redirect
        $permissionManager = new PermissionManager($db, $user['id']);
        
        $target_route = '';
        $orders_module_route = yaman_app_path('/modules/orders/index.php');
        
        // 1. Check if the user has permission for the desired default page: /modules/orders/index.php
        if ($permissionManager->hasPermission('orders', 'view')) {
            // If yes, redirect to the preferred route
            $target_route = $orders_module_route;
        } else {
            // 2. If no permission for orders, redirect to the first allowed route (which handles admin/other modules)
            $target_route = $permissionManager->getFirstAllowedRoute();
        }
        
        header("Location: $target_route");
        exit();
        
        // --- END EDITED REDIRECT LOGIC ---
        
    } catch (PDOException $e) {
        error_log('Login request failed: ' . $e->getMessage());
        $error_message = 'تعذر تسجيل الدخول الآن. حاول مرة أخرى لاحقاً.';
    } catch (Exception $e) {
        $error_message = $e->getMessage();
        $is_credentials_error = (strpos($error_message, 'كلمة المرور غير صحيحة') !== false);
    }
}

$page_title = 'تسجيل الدخول';
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $page_title; ?> - نظام إدارة يمان</title>

    <!-- CSRF Token Meta Tag -->
    <meta name="csrf-token" content="<?php echo $csrf_token; ?>">

    <!-- Security Headers -->
    <meta http-equiv="X-Content-Type-Options" content="nosniff">
    <meta http-equiv="X-Frame-Options" content="SAMEORIGIN">
    <meta http-equiv="X-XSS-Protection" content="1; mode=block">

    <!-- TailwindCSS -->
    <script src="https://cdn.tailwindcss.com"></script>

    <!-- Google Fonts for Arabic -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;600;700;800&display=swap" rel="stylesheet">

    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">

    <style>
        :root {
            --gold: #d4a24c;
            --gold-soft: #f3d9a4;
            --plum: #5b1f3d;
            --plum-deep: #2a0f1f;
            --ink: #1f1a24;
            --muted: #6b6470;
            --line: #e7e1e8;
            --surface: #ffffff;
            --danger-bg: #fdecec;
            --danger-ink: #9b1c1c;
        }
        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                --surface: #1d1823;
                --ink: #f4eef5;
                --muted: #b8aebd;
                --line: #3a3142;
                --danger-bg: #3a1c22;
                --danger-ink: #fca5a5;
            }
        }
        :root[data-theme="dark"] {
            --surface: #1d1823;
            --ink: #f4eef5;
            --muted: #b8aebd;
            --line: #3a3142;
            --danger-bg: #3a1c22;
            --danger-ink: #fca5a5;
        }

        html, body { min-height: 100%; }
        body {
            font-family: 'Cairo', system-ui, -apple-system, Arial, sans-serif;
            color: var(--ink);
            background:
                radial-gradient(1200px 600px at 10% -10%, rgba(212,162,76,.25), transparent 60%),
                radial-gradient(900px 500px at 110% 110%, rgba(91,31,61,.55), transparent 60%),
                linear-gradient(135deg, var(--plum-deep) 0%, var(--plum) 100%);
            background-attachment: fixed;
        }

        .shell {
            width: 100%;
            max-width: 980px;
            display: grid;
            grid-template-columns: 1fr;
            border-radius: 28px;
            overflow: hidden;
            box-shadow: 0 30px 80px -20px rgba(0,0,0,.55);
            background: var(--surface);
        }
        @media (min-width: 880px) {
            .shell { grid-template-columns: 1.05fr 1fr; }
        }

        /* Brand panel */
        .brand {
            position: relative;
            color: #fff;
            padding: 48px 40px;
            background:
                linear-gradient(160deg, rgba(42,15,31,.92) 0%, rgba(91,31,61,.92) 100%);
            overflow: hidden;
        }
        .brand::before, .brand::after {
            content: "";
            position: absolute;
            border-radius: 50%;
            border: 1px solid rgba(243,217,164,.25);
            pointer-events: none;
        }
        .brand::before { width: 420px; height: 420px; top: -160px; left: -160px; }
        .brand::after  { width: 260px; height: 260px; bottom: -90px; right: -90px; }
        .logo {
            width: 76px; height: 76px; border-radius: 22px;
            display: grid; place-items: center;
            background: linear-gradient(135deg, var(--gold-soft), var(--gold));
            color: var(--plum-deep);
            box-shadow: 0 12px 30px -8px rgba(212,162,76,.6);
            font-size: 30px;
        }
        .brand h1 { font-size: 28px; font-weight: 800; margin-top: 22px; letter-spacing: .2px; }
        .brand p.lead { color: rgba(255,255,255,.78); font-size: 14px; margin-top: 8px; line-height: 1.8; }
        .feature-list { margin-top: 28px; display: grid; gap: 12px; }
        .feature {
            display: flex; align-items: center; gap: 12px;
            padding: 12px 14px; border-radius: 14px;
            background: rgba(255,255,255,.06);
            border: 1px solid rgba(255,255,255,.08);
            font-size: 13px;
        }
        .feature i {
            width: 32px; height: 32px; border-radius: 10px;
            display: grid; place-items: center;
            background: rgba(212,162,76,.18); color: var(--gold-soft);
            flex-shrink: 0;
        }

        /* Form panel */
        .form-panel { padding: 48px 40px; }
        @media (max-width: 879px) {
            .brand { padding: 32px 24px; }
            .form-panel { padding: 32px 24px; }
            .shell { border-radius: 22px; }
        }
        .form-panel h2 { font-size: 22px; font-weight: 800; }
        .form-panel .sub { color: var(--muted); font-size: 14px; margin-top: 6px; }

        .field-label {
            display: block; font-size: 13px; font-weight: 600;
            color: var(--ink); margin-bottom: 8px;
        }
        .field { position: relative; }
        .field > i.lead-icon {
            position: absolute; right: 14px; top: 50%; transform: translateY(-50%);
            color: var(--muted); pointer-events: none;
        }
        .input {
            width: 100%;
            padding: 13px 44px 13px 14px;
            border-radius: 14px;
            border: 1.5px solid var(--line);
            background: transparent;
            color: var(--ink);
            font-size: 15px;
            outline: none;
            transition: border-color .2s, box-shadow .2s, background .2s;
        }
        .input::placeholder { color: var(--muted); opacity: .8; }
        .input:focus {
            border-color: var(--gold);
            box-shadow: 0 0 0 4px rgba(212,162,76,.18);
        }
        .toggle-pass {
            position: absolute; left: 10px; top: 50%; transform: translateY(-50%);
            width: 36px; height: 36px; border-radius: 10px;
            display: grid; place-items: center;
            color: var(--muted); background: transparent; border: 0; cursor: pointer;
        }
        .toggle-pass:hover { color: var(--ink); background: rgba(127,127,127,.12); }
        .input.has-toggle { padding-left: 52px; }

        .checkbox-row { display: flex; align-items: center; gap: 10px; font-size: 14px; color: var(--ink); cursor: pointer; user-select: none; }
        .checkbox-row input {
            width: 18px; height: 18px; accent-color: var(--plum);
        }

        .btn-primary {
            width: 100%;
            display: flex; align-items: center; justify-content: center; gap: 10px;
            padding: 14px 18px;
            border-radius: 14px;
            font-size: 15px; font-weight: 700; color: #fff;
            background: linear-gradient(135deg, var(--plum) 0%, #7c2d52 100%);
            box-shadow: 0 14px 30px -12px rgba(91,31,61,.7);
            border: 0; cursor: pointer;
            transition: transform .15s, box-shadow .2s, opacity .2s;
        }
        .btn-primary:hover { transform: translateY(-1px); box-shadow: 0 18px 36px -12px rgba(91,31,61,.8); }
        .btn-primary:active { transform: translateY(0); }
        .btn-primary:disabled { opacity: .7; cursor: not-allowed; transform: none; }
        .btn-primary:focus-visible { outline: 3px solid rgba(212,162,76,.5); outline-offset: 3px; }

        .alert {
            display: flex; align-items: flex-start; gap: 10px;
            padding: 12px 14px; border-radius: 14px; font-size: 14px; line-height: 1.6;
            background: var(--danger-bg); color: var(--danger-ink);
            border: 1px solid rgba(220,38,38,.25);
            margin-bottom: 20px;
        }
        .alert.info {
            background: rgba(212,162,76,.12); color: var(--ink);
            border-color: rgba(212,162,76,.35);
        }

        .trust {
            margin-top: 28px; padding-top: 22px;
            border-top: 1px solid var(--line);
        }
        .trust-title { font-size: 12px; font-weight: 700; color: var(--muted); margin-bottom: 12px; }
        .trust-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; font-size: 12px; color: var(--muted); }
        .trust-grid div { display: flex; align-items: center; gap: 8px; }
        .trust-grid i { color: #16a34a; }

        .footer-note {
            margin-top: 22px; text-align: center; color: rgba(255,255,255,.7); font-size: 12px;
        }

        @media (prefers-reduced-motion: reduce) {
            * { transition: none !important; animation: none !important; }
        }
    </style>
</head>
<body class="min-h-screen flex items-center justify-center p-4 sm:p-8">

    <div class="w-full flex flex-col items-center">
        <div class="shell">
            <!-- Brand panel -->
            <aside class="brand">
                <div class="logo"><i class="fas fa-store"></i></div>
                <h1>نظام إدارة يمان</h1>
                <p class="lead">لوحة التحكم الخاصة بالطلبات والمحاسبة والمخزون، في مكان واحد.</p>

                <div class="feature-list">
                    <div class="feature">
                        <i class="fas fa-shield-halved"></i>
                        <span>رمز أمان لكل نموذج وحماية من تكرار المحاولات</span>
                    </div>
                    <div class="feature">
                        <i class="fas fa-lock"></i>
                        <span>كلمات المرور مخزنة بتجزئة آمنة ولا تُعرض أبداً</span>
                    </div>
                    <div class="feature">
                        <i class="fas fa-clock-rotate-left"></i>
                        <span>جلسة آمنة مع خروج تلقائي بعد 30 دقيقة من عدم النشاط</span>
                    </div>
                </div>
            </aside>

            <!-- Form panel -->
            <main class="form-panel">
                <h2>تسجيل الدخول</h2>
                <p class="sub">أدخل بياناتك للوصول إلى حسابك</p>

                <!-- Wrong credentials: show a popup instead of the inline error box -->
                <?php if ($is_credentials_error): ?>
                <script>
                    document.addEventListener('DOMContentLoaded', function () {
                        alert(<?php echo json_encode('اسم المستخدم أو كلمة المرور غير صحيحة'); ?>);
                    });
                </script>
                <?php endif; ?>

                <!-- Error Message -->
                <?php if ($error_message && !$is_credentials_error): ?>
                <div class="alert mt-6" role="alert">
                    <i class="fas fa-circle-exclamation mt-0.5"></i>
                    <span><?php echo htmlspecialchars($error_message); ?></span>
                </div>
                <?php endif; ?>

                <!-- Success Message -->
                <?php if ($success_message): ?>
                <div class="alert info mt-6" role="alert">
                    <i class="fas fa-circle-check mt-0.5"></i>
                    <span><?php echo htmlspecialchars($success_message); ?></span>
                </div>
                <?php endif; ?>

                <form method="POST" action="" class="mt-8 space-y-6">
                    <!-- CSRF Token -->
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">

                    <!-- Username -->
                    <div>
                        <label for="username" class="field-label">اسم المستخدم أو البريد الإلكتروني</label>
                        <div class="field">
                            <i class="fas fa-user lead-icon"></i>
                            <input id="username" name="username" type="text" required
                                   class="input"
                                   placeholder="أدخل اسم المستخدم"
                                   autocomplete="username">
                        </div>
                    </div>

                    <!-- Password -->
                    <div>
                        <label for="password" class="field-label">كلمة المرور</label>
                        <div class="field">
                            <i class="fas fa-lock lead-icon"></i>
                            <input id="password" name="password" type="password" required
                                   class="input has-toggle"
                                   placeholder="أدخل كلمة المرور"
                                   autocomplete="current-password">
                            <button type="button" onclick="togglePassword()" class="toggle-pass" aria-label="إظهار كلمة المرور">
                                <i id="passwordIcon" class="fas fa-eye"></i>
                            </button>
                        </div>
                    </div>

                    <!-- Remember Me -->
                    <label class="checkbox-row">
                        <input id="remember_me" name="remember_me" type="checkbox">
                        <span>تذكرني لمدة 120 دقيقة</span>
                    </label>

                    <!-- Submit -->
                    <button type="submit" class="btn-primary">
                        <i class="fas fa-right-to-bracket"></i>
                        <span>تسجيل الدخول</span>
                    </button>
                </form>

                <div class="trust">
                    <p class="trust-title">إجراءات حماية تسجيل الدخول</p>
                    <div class="trust-grid">
                        <div><i class="fas fa-circle-check"></i><span>رمز أمان للنموذج</span></div>
                        <div><i class="fas fa-circle-check"></i><span>تحديد محاولات الدخول</span></div>
                        <div><i class="fas fa-circle-check"></i><span>تجزئة آمنة لكلمات المرور</span></div>
                        <div><i class="fas fa-circle-check"></i><span>جلسات آمنة (120 دقيقة)</span></div>
                    </div>
                </div>
            </main>
        </div>

        <p class="footer-note">
            <i class="fas fa-shield-halved ml-1"></i>
            محمي بإجراءات أمان متعددة الطبقات
        </p>
    </div>

    <script>
        // Toggle password visibility
        function togglePassword() {
            const passwordInput = document.getElementById('password');
            const passwordIcon = document.getElementById('passwordIcon');
            const showing = passwordInput.type === 'text';

            passwordInput.type = showing ? 'password' : 'text';
            passwordIcon.classList.toggle('fa-eye', showing);
            passwordIcon.classList.toggle('fa-eye-slash', !showing);
        }

        // Auto-focus username field
        document.getElementById('username').focus();

        // Prevent multiple form submissions
        document.querySelector('form').addEventListener('submit', function () {
            const submitBtn = this.querySelector('button[type="submit"]');
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>جاري تسجيل الدخول...</span>';
        });
    </script>
</body>
</html>
