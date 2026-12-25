<?php
require_once '../config/database.php';
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!empty($_SESSION['user_id'])) {
    header("Location: " . (($_SESSION['role'] ?? '') === 'admin' ? '../admin/bookings.php' : '../user/book.php'));
    exit;
}

$errors    = [];
$full_name = '';
$email     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name        = trim($_POST['full_name'] ?? '');
    $email            = trim($_POST['email'] ?? '');
    $password         = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if ($full_name === '' || $email === '' || $password === '') {
        $errors[] = "Vui lòng nhập đầy đủ họ tên, email và mật khẩu.";
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Địa chỉ Email không hợp lệ.";
    }
    if (strlen($password) < 6) {
        $errors[] = "Mật khẩu phải có ít nhất 6 ký tự.";
    }
    if ($password !== $confirm_password) {
        $errors[] = "Mật khẩu nhập lại không khớp.";
    }

    if (empty($errors)) {
        $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmtCheck->execute([$email]);
        if ($stmtCheck->fetch()) {
            $errors[] = "Email này đã được đăng ký. Vui lòng dùng Email khác hoặc đăng nhập!";
        }
    }

    if (empty($errors)) {
        try {
            // Tự dò tên cột mật khẩu thực tế trong bảng users (password_hash / password / pass...)
            $cols = $pdo->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
            $passCol = 'password_hash';
            foreach (['password_hash', 'password', 'user_password', 'pass', 'mat_khau'] as $cand) {
                if (in_array($cand, $cols, true)) {
                    $passCol = $cand;
                    break;
                }
            }

            // Tự nhận diện tên role khách hàng ('user' hoặc 'customer')
            $colRole     = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
            $defaultRole = (!empty($colRole['Type']) && stripos($colRole['Type'], 'customer') !== false) ? 'customer' : 'user';

            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

            $stmtInsert = $pdo->prepare("
                INSERT INTO users (full_name, email, `{$passCol}`, role)
                VALUES (:full_name, :email, :password, :role)
            ");
            $stmtInsert->execute([
                ':full_name' => $full_name,
                ':email'     => $email,
                ':password'  => $hashedPassword,
                ':role'      => $defaultRole
            ]);

            header("Location: login.php?registered=1&email=" . urlencode($email));
            exit;
        } catch (Exception $e) {
            $errors[] = "Lỗi lưu tài khoản: " . $e->getMessage();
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
    <title>Đăng ký tài khoản - The Sóng Vũng Tàu</title>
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
            max-width: 440px;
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
        <small class="text-light">Đăng Ký Tài Khoản Khách Hàng</small>
    </div>
    <div class="card-body p-4 bg-white">
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger py-2 small"><?= implode('<br>', array_map('htmlspecialchars', $errors)) ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="mb-3">
                <label class="form-label fw-bold small">Họ và tên</label>
                <input type="text" name="full_name" class="form-control" placeholder="VD: Nguyễn Văn A"
                       value="<?= htmlspecialchars($full_name) ?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold small">Email đăng nhập</label>
                <input type="email" name="email" class="form-control" placeholder="nhapemail@gmail.com"
                       value="<?= htmlspecialchars($email) ?>" required>
            </div>

            <div class="mb-3">
                <label class="form-label fw-bold small">Mật khẩu (tối thiểu 6 ký tự)</label>
                <input type="password" name="password" class="form-control" placeholder="Nhập mật khẩu..." minlength="6" required>
            </div>

            <div class="mb-4">
                <label class="form-label fw-bold small">Nhập lại mật khẩu</label>
                <input type="password" name="confirm_password" class="form-control" placeholder="Nhập lại mật khẩu..." minlength="6" required>
            </div>

            <button type="submit" class="btn btn-primary w-100 fw-bold py-2">TẠO TÀI KHOẢN</button>
        </form>

        <hr class="my-3">
        <div class="text-center small">
            Đã có tài khoản?
            <a href="login.php" class="fw-bold text-decoration-none">Đăng nhập ngay</a>
        </div>
    </div>
</div>

</body>
</html>