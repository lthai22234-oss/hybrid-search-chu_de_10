<?php
require_once '../config/database.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['user_id'])) {
    header("Location: " . (($_SESSION['role'] ?? '') === 'admin' ? '../admin/bookings.php' : '../user/book.php'));
    exit;
}

$error = '';
$email = trim($_GET['email'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email    = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = "Vui lòng nhập đầy đủ Email và mật khẩu.";
    } else {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        $dbPass = '';
        if ($user) {
            foreach (['password_hash', 'password', 'user_password', 'pass', 'mat_khau'] as $cand) {
                if (isset($user[$cand]) && $user[$cand] !== '') {
                    $dbPass = $user[$cand];
                    break;
                }
            }
        }

        $isValidPass = $user && $dbPass !== '' && (
            password_verify($password, $dbPass) ||
            $password === $dbPass
        );

        if ($isValidPass) {
            $_SESSION['user_id']   = $user['id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['email']     = $user['email'];
            $_SESSION['role']      = $user['role'];

            if ($user['role'] === 'admin') {
                header("Location: ../admin/bookings.php");
            } else {
                header("Location: ../user/book.php");
            }
            exit;
        } else {
            $error = "Email hoặc mật khẩu không chính xác!";
        }
    }
}

$uploadDir  = dirname(__DIR__) . '/uploads/';
$bgBeachUrl = file_exists($uploadDir . 'bg_vungtau.jpg')
    ? '../uploads/bg_vungtau.jpg?v=' . filemtime($uploadDir . 'bg_vungtau.jpg')
    : 'https://images.unsplash.com/photo-1507525428034-b723cf961d3e?auto=format&fit=crop&w=1600&q=80';

$bannerTheSongUrl = file_exists($uploadDir . 'banner_thesong.jpg')
    ? '../uploads/banner_thesong.jpg?v=' . filemtime($uploadDir . 'banner_thesong.jpg')
    : 'https://images.unsplash.com/photo-1582719508461-905c673771fd?auto=format&fit=crop&w=1200&q=85';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đăng nhập - The Sóng Vũng Tàu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-image: linear-gradient(rgba(12, 24, 46, 0.62), rgba(12, 24, 46, 0.78)),
                              url('<?= $bgBeachUrl ?>');
            background-size: cover;
            background-position: center;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .auth-card {
            width: 100%;
            max-width: 420px;
            border-radius: 12px;
            overflow: hidden;
        }
        .auth-header {
            background-image: linear-gradient(rgba(0, 0, 0, 0.45), rgba(0, 0, 0, 0.72)),
                              url('<?= $bannerTheSongUrl ?>');
            background-size: cover;
            background-position: center;
            padding: 32px 20px;
            border-bottom: none;
        }
    </style>
</head>
<body>

<div class="card shadow-lg border-0 auth-card">
    <div class="card-header auth-header text-center">
        <h5 class="fw-bold text-warning mb-0">THE SÓNG VŨNG TÀU</h5>
        <small class="text-light">Hệ Thống Đặt Căn Hộ Nghỉ Dưỡng</small>
    </div>
    <div class="card-body p-4 bg-white">
        <?php if (isset($_GET['registered'])): ?>
            <div class="alert alert-success py-2 small">
                Đăng ký tài khoản thành công! Vui lòng đăng nhập bên dưới.
            </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="alert alert-danger py-2 small"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="mb-3">
                <label class="form-label fw-bold small">Email</label>
                <input type="email" name="email" class="form-control" placeholder="Nhập email..."
                       value="<?= htmlspecialchars($email) ?>" required>
            </div>

            <div class="mb-4">
                <label class="form-label fw-bold small">Mật khẩu</label>
                <input type="password" name="password" class="form-control" placeholder="Nhập mật khẩu..." required>
            </div>

            <button type="submit" class="btn btn-primary w-100 fw-bold py-2">ĐĂNG NHẬP</button>
        </form>

        <hr class="my-3">
        <div class="text-center small">
            Chưa có tài khoản?
            <a href="register.php" class="fw-bold text-decoration-none">Đăng ký tài khoản mới</a>
        </div>
    </div>
</div>

</body>
</html>