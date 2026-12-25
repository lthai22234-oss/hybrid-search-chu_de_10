<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require_once '../config/database.php';
require_once '../includes/auth.php';
requireAdmin();

try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS status ENUM('pending','approved','cancelled') DEFAULT 'pending'");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS customer_email VARCHAR(150) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS payment_status ENUM('unpaid','paid') DEFAULT 'unpaid'");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS payment_method VARCHAR(50) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS transaction_code VARCHAR(50) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS paid_at DATETIME DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS created_at DATETIME DEFAULT CURRENT_TIMESTAMP");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS status ENUM('available','maintenance') DEFAULT 'available'");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS image_url VARCHAR(500) DEFAULT NULL");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS sub_image1 VARCHAR(500) DEFAULT NULL");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS sub_image2 VARCHAR(500) DEFAULT NULL");

    // Tự động hủy đơn chưa thanh toán quá hạn 15 phút để đồng bộ số liệu với trang khách
    $pdo->exec("
        UPDATE bookings
        SET status = 'cancelled'
        WHERE (status IS NULL OR status = 'pending')
          AND (payment_status IS NULL OR payment_status != 'paid')
          AND created_at IS NOT NULL
          AND TIMESTAMPDIFF(SECOND, created_at, NOW()) >= 900
    ");
} catch (Exception $e) {}

$uploadDir = dirname(__DIR__) . '/uploads/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

function validateUploadedImage($fileKey, &$errMsg) {
    if (empty($_FILES[$fileKey]['name'])) {
        return false;
    }
    if ($_FILES[$fileKey]['error'] !== UPLOAD_ERR_OK) {
        $errMsg = "Tải ảnh lên thất bại (mã lỗi " . $_FILES[$fileKey]['error'] . ").";
        return false;
    }
    if ($_FILES[$fileKey]['size'] > 5 * 1024 * 1024) {
        $errMsg = "Dung lượng file ảnh vượt quá 5MB.";
        return false;
    }
    $ext = strtolower(pathinfo($_FILES[$fileKey]['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
        $errMsg = "File không hợp lệ! Chỉ chấp nhận ảnh JPG, JPEG, PNG, WEBP hoặc GIF.";
        return false;
    }
    if (@getimagesize($_FILES[$fileKey]['tmp_name']) === false) {
        $errMsg = "Nội dung file không phải hình ảnh hợp lệ.";
        return false;
    }
    return $ext;
}

function handleImageUpload($fileKey, $urlKey, &$errMsg) {
    global $uploadDir;
    if (!empty($_FILES[$fileKey]['name'])) {
        $ext = validateUploadedImage($fileKey, $errMsg);
        if ($ext === false) {
            return false;
        }
        $newFileName = 'thesong_' . time() . '_' . rand(100, 999) . '.' . $ext;
        if (move_uploaded_file($_FILES[$fileKey]['tmp_name'], $uploadDir . $newFileName)) {
            return '../uploads/' . $newFileName;
        }
        $errMsg = "Không thể lưu file ảnh lên máy chủ.";
        return false;
    }

    $url = trim($_POST[$urlKey] ?? '');
    if ($url !== '') {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $errMsg = "Đường dẫn link ảnh không hợp lệ.";
            return false;
        }
        return $url;
    }
    return null;
}

function buildAdminPageUrl($page, $search = '') {
    $params = [];
    if ($search !== '') {
        $params['q'] = $search;
    }
    if ($page > 1) {
        $params['page'] = $page;
    }
    $qs = http_build_query($params);
    return 'bookings.php' . ($qs !== '' ? '?' . $qs : '');
}

function textContains($haystack, $needle) {
    if ($needle === '') return true;
    if (function_exists('mb_stripos')) {
        return mb_stripos((string)$haystack, $needle, 0, 'UTF-8') !== false;
    }
    return stripos((string)$haystack, $needle) !== false;
}

// 1. Xử lý Hủy phiếu đặt căn hộ (giữ nguyên trang & từ khóa tìm kiếm hiện tại)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['booking_id'], $_POST['action'])) {
    $bookingId = (int)$_POST['booking_id'];
    $backPage  = max(1, (int)($_POST['current_page'] ?? 1));
    $backQ     = trim($_POST['current_q'] ?? '');

    if ($bookingId > 0 && $_POST['action'] === 'cancel') {
        try {
            $stmt = $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?");
            $stmt->execute([$bookingId]);
            $_SESSION['admin_success'] = "Đã hủy phiếu đặt #{$bookingId} thành công.";
        } catch (Exception $e) {
            $_SESSION['admin_error'] = "Không thể hủy phiếu đặt: " . $e->getMessage();
        }
    }
    header("Location: " . buildAdminPageUrl($backPage, $backQ));
    exit;
}

// 2. Xử lý Cập nhật hình ảnh thực tế cho từng căn hộ
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_room_images'])) {
    $roomId  = (int)($_POST['room_id'] ?? 0);
    $err     = '';
    $imgMain = handleImageUpload('file_main', 'url_main', $err);
    $imgSub1 = ($err === '') ? handleImageUpload('file_sub1', 'url_sub1', $err) : null;
    $imgSub2 = ($err === '') ? handleImageUpload('file_sub2', 'url_sub2', $err) : null;

    if ($err !== '') {
        $_SESSION['admin_error'] = $err;
    } elseif ($roomId > 0) {
        $stmtCur = $pdo->prepare("SELECT image_url, sub_image1, sub_image2 FROM rooms WHERE id = ?");
        $stmtCur->execute([$roomId]);
        $cur = $stmtCur->fetch();

        if ($cur) {
            $stmtUpd = $pdo->prepare("UPDATE rooms SET image_url = ?, sub_image1 = ?, sub_image2 = ? WHERE id = ?");
            $stmtUpd->execute([
                $imgMain ?: ($cur['image_url'] ?? null),
                $imgSub1 ?: ($cur['sub_image1'] ?? null),
                $imgSub2 ?: ($cur['sub_image2'] ?? null),
                $roomId
            ]);
            $_SESSION['admin_success'] = "Đã cập nhật hình ảnh căn hộ thành công!";
        }
    }
    header("Location: bookings.php");
    exit;
}

// 3. Xử lý Upload ảnh nền Biển Vũng Tàu & Banner Tòa nhà The Sóng
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_site_bg'])) {
    $err     = '';
    $updated = false;

    if (!empty($_FILES['bg_beach']['name'])) {
        if (validateUploadedImage('bg_beach', $err) !== false) {
            move_uploaded_file($_FILES['bg_beach']['tmp_name'], $uploadDir . 'bg_vungtau.jpg');
            $updated = true;
        }
    }
    if ($err === '' && !empty($_FILES['bg_building']['name'])) {
        if (validateUploadedImage('bg_building', $err) !== false) {
            move_uploaded_file($_FILES['bg_building']['tmp_name'], $uploadDir . 'banner_thesong.jpg');
            $updated = true;
        }
    }

    if ($err !== '') {
        $_SESSION['admin_error'] = $err;
    } elseif ($updated) {
        $_SESSION['admin_success'] = "Đã cập nhật ảnh nền website thành công!";
    } else {
        $_SESSION['admin_error'] = "Vui lòng chọn ít nhất 1 file ảnh trước khi bấm cập nhật.";
    }
    header("Location: bookings.php");
    exit;
}

// 4. Xử lý Thêm căn hộ mới
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_room'])) {
    $rName  = trim($_POST['room_name'] ?? '');
    $rCap   = (int)($_POST['capacity'] ?? 0);
    $rPrice = (float)($_POST['price_per_hour'] ?? 0);
    $err    = '';

    if (mb_strlen($rName) < 2 || mb_strlen($rName) > 150) {
        $err = "Tên căn hộ phải từ 2 đến 150 ký tự.";
    } elseif ($rCap < 1 || $rCap > 50) {
        $err = "Sức chứa phải là số nguyên từ 1 đến 50 khách.";
    } elseif ($rPrice < 10000 || $rPrice > 50000000) {
        $err = "Đơn giá/giờ phải từ 10,000đ đến 50,000,000đ.";
    }

    $imgMain = null;
    if ($err === '') {
        $imgMain = handleImageUpload('new_room_file', 'new_room_url', $err);
    }

    if ($err !== '') {
        $_SESSION['admin_error'] = $err;
    } else {
        $stmt = $pdo->prepare("INSERT INTO rooms (room_name, capacity, price_per_hour, image_url) VALUES (?, ?, ?, ?)");
        $stmt->execute([$rName, $rCap, $rPrice, $imgMain]);
        $_SESSION['admin_success'] = "Đã thêm căn hộ mới thành công!";
    }
    header("Location: bookings.php");
    exit;
}

$adminSuccess = $_SESSION['admin_success'] ?? '';
$adminError   = $_SESSION['admin_error'] ?? '';
unset($_SESSION['admin_success'], $_SESSION['admin_error']);

// 5. Lấy danh sách đặt căn hộ & tính thống kê tổng
$bookings = $pdo->query("
    SELECT b.*, r.room_name, r.price_per_hour,
           GROUP_CONCAT(s.service_name SEPARATOR ', ') AS attached_services,
           COALESCE(SUM(s.price), 0) AS srv_cost
    FROM bookings b
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN booking_services bs ON b.id = bs.booking_id
    LEFT JOIN services s ON bs.service_id = s.id
    GROUP BY b.id
    ORDER BY
        CASE
            WHEN b.status = 'cancelled' THEN 3
            WHEN b.status = 'approved' OR b.payment_status = 'paid' THEN 1
            ELSE 2
        END ASC,
        b.id DESC
")->fetchAll();

$allRooms = $pdo->query("SELECT * FROM rooms ORDER BY id ASC")->fetchAll();

$totalCount     = count($bookings);
$pendingCount   = 0;
$approvedCount  = 0;
$cancelledCount = 0;
$totalRevenue   = 0;
$dailyStats     = [];

foreach ($bookings as &$b) {
    $rowLower = array_change_key_case($b, CASE_LOWER);
    $st       = !empty($rowLower['status']) ? strtolower($rowLower['status']) : 'pending';
    $isPaid   = (($rowLower['payment_status'] ?? 'unpaid') === 'paid');

    if ($st !== 'cancelled' && $isPaid) {
        $st = 'approved';
    }
    $b['_status']  = $st;
    $b['_is_paid'] = $isPaid;

    $hours = (strtotime($b['end_time']) - strtotime($b['start_time'])) / 3600;
    if ($hours <= 0) {
        $hours += 24;
    }
    $b['_total_price'] = round(($hours * $b['price_per_hour']) + $b['srv_cost']);

    if ($st === 'approved') {
        $approvedCount++;
        $totalRevenue += $b['_total_price'];
    } elseif ($st === 'cancelled') {
        $cancelledCount++;
    } else {
        $pendingCount++;
    }

    $d = $b['booking_date'];
    if (!isset($dailyStats[$d])) {
        $dailyStats[$d] = ['total' => 0, 'approved' => 0];
    }
    $dailyStats[$d]['total']++;
    if ($st === 'approved') {
        $dailyStats[$d]['approved']++;
    }
}
unset($b);
krsort($dailyStats);

// 6. Lọc theo từ khóa tìm kiếm & Phân trang (5 phiếu / trang)
$searchQuery      = trim($_GET['q'] ?? '');
$filteredBookings = $bookings;

if ($searchQuery !== '') {
    $filteredBookings = array_values(array_filter($bookings, function ($b) use ($searchQuery) {
        $searchPool = implode(' ', [
            '#' . $b['id'],
            $b['customer_name'] ?? '',
            $b['customer_phone'] ?? '',
            $b['room_name'] ?? '',
            $b['transaction_code'] ?? '',
            date('d/m/Y', strtotime($b['booking_date'])),
            $b['payment_method'] ?? ''
        ]);
        return textContains($searchPool, $searchQuery);
    }));
}

$perPage       = 5;
$filteredCount = count($filteredBookings);
$totalPages    = max(1, (int)ceil($filteredCount / $perPage));
$currentPage   = (int)($_GET['page'] ?? 1);
if ($currentPage < 1) {
    $currentPage = 1;
} elseif ($currentPage > $totalPages) {
    $currentPage = $totalPages;
}
$offset        = ($currentPage - 1) * $perPage;
$pagedBookings = array_slice($filteredBookings, $offset, $perPage);
$fromRow       = $filteredCount > 0 ? ($offset + 1) : 0;
$toRow         = min($offset + $perPage, $filteredCount);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Quản lý đặt căn hộ - The Sóng Vũng Tàu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

<nav class="navbar navbar-expand-lg navbar-dark bg-dark mb-4">
    <div class="container">
        <a class="navbar-brand fw-bold text-warning" href="bookings.php">BAN QUẢN LÝ THE SÓNG VŨNG TÀU</a>
        <div class="d-flex align-items-center gap-2">
            <a href="../user/book.php" class="btn btn-sm btn-info fw-bold">Xem Giao Diện Khách Đặt Phòng</a>
            <span class="text-white-50 mx-1">|</span>
            <span class="text-light small me-2">Quản lý: <strong><?= htmlspecialchars($_SESSION['full_name']) ?></strong></span>
            <a href="../auth/logout.php" class="btn btn-sm btn-danger">Đăng xuất</a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <?php if ($adminSuccess !== ''): ?>
        <div class="alert alert-success py-2 small"><?= htmlspecialchars($adminSuccess) ?></div>
    <?php endif; ?>
    <?php if ($adminError !== ''): ?>
        <div class="alert alert-danger py-2 small"><?= htmlspecialchars($adminError) ?></div>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="card border-start border-primary border-4 shadow-sm h-100">
                <div class="card-body py-2">
                    <div class="text-muted small fw-bold">TỔNG PHIẾU ĐẶT</div>
                    <h4 class="fw-bold mb-0"><?= $totalCount ?></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-start border-warning border-4 shadow-sm h-100">
                <div class="card-body py-2">
                    <div class="text-muted small fw-bold">CHỜ THANH TOÁN</div>
                    <h4 class="fw-bold text-warning mb-0"><?= $pendingCount ?></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-start border-success border-4 shadow-sm h-100">
                <div class="card-body py-2">
                    <div class="text-muted small fw-bold">ĐÃ XÁC NHẬN</div>
                    <div class="d-flex align-items-baseline justify-content-between">
                        <h4 class="fw-bold text-success mb-0"><?= $approvedCount ?></h4>
                        <span class="small fw-semibold text-success"><?= number_format($totalRevenue) ?>đ</span>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-start border-danger border-4 shadow-sm h-100">
                <div class="card-body py-2">
                    <div class="text-muted small fw-bold">ĐÃ HỦY</div>
                    <h4 class="fw-bold text-danger mb-0"><?= $cancelledCount ?></h4>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>Danh Sách Phiếu Đặt Căn Hộ The Sóng</span>
                    <form method="GET" action="bookings.php" class="d-flex gap-1">
                        <input type="text" name="q" class="form-control form-control-sm" style="width: 210px;"
                               placeholder="Tìm tên, SĐT, mã GD..." value="<?= htmlspecialchars($searchQuery) ?>">
                        <button type="submit" class="btn btn-sm btn-primary">Tìm</button>
                        <?php if ($searchQuery !== ''): ?>
                            <a href="bookings.php" class="btn btn-sm btn-outline-secondary">Xóa</a>
                        <?php endif; ?>
                    </form>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-hover mb-0 align-middle">
                            <thead class="table-dark small">
                                <tr>
                                    <th>Mã</th>
                                    <th>Khách đặt</th>
                                    <th>Căn hộ &amp; Khung giờ</th>
                                    <th>Dịch vụ kèm</th>
                                    <th>Thanh toán</th>
                                    <th>Trạng thái</th>
                                    <th>Xử lý</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($pagedBookings)): ?>
                                    <tr>
                                        <td colspan="7" class="text-center py-4 text-muted">
                                            <?= $searchQuery !== '' ? 'Không tìm thấy phiếu đặt nào khớp từ khóa.' : 'Chưa có phiếu đặt căn hộ nào.' ?>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($pagedBookings as $b):
                                        $st     = $b['_status'];
                                        $isPaid = $b['_is_paid'];
                                    ?>
                                    <tr>
                                        <td class="fw-bold">#<?= $b['id'] ?></td>
                                        <td>
                                            <div class="fw-bold"><?= htmlspecialchars($b['customer_name']) ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($b['customer_phone']) ?></small>
                                        </td>
                                        <td>
                                            <div class="fw-semibold text-primary"><?= htmlspecialchars($b['room_name']) ?></div>
                                            <small><?= date('d/m/Y', strtotime($b['booking_date'])) ?> (<?= substr($b['start_time'], 0, 5) ?> - <?= substr($b['end_time'], 0, 5) ?>)</small>
                                        </td>
                                        <td class="small"><?= htmlspecialchars($b['attached_services'] ?? 'Không') ?></td>
                                        <td>
                                            <div class="fw-bold"><?= number_format($b['_total_price']) ?>đ</div>
                                            <?php if ($st === 'cancelled'): ?>
                                                <?php if ($isPaid): ?>
                                                    <span class="badge bg-secondary" style="font-size: 0.7rem;">Đã hủy / Hoàn tiền</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary" style="font-size: 0.7rem;">Chưa thanh toán</span>
                                                <?php endif; ?>
                                            <?php elseif ($isPaid): ?>
                                                <span class="badge bg-success" style="font-size: 0.7rem;">
                                                    Đã TT • <?= htmlspecialchars($b['payment_method'] ?: 'VietQR') ?>
                                                </span>
                                                <?php if (!empty($b['transaction_code'])): ?>
                                                    <div class="text-muted" style="font-size: 0.7rem;"><?= htmlspecialchars($b['transaction_code']) ?></div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="badge bg-secondary" style="font-size: 0.7rem;">Chưa thanh toán</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($st === 'approved'): ?>
                                                <span class="badge bg-success">Đã xác nhận</span>
                                            <?php elseif ($st === 'cancelled'): ?>
                                                <span class="badge bg-danger">Đã hủy</span>
                                            <?php else: ?>
                                                <span class="badge bg-warning text-dark">Chờ thanh toán</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div class="d-flex flex-column gap-1">
                                                <?php if ($isPaid && $st !== 'cancelled'): ?>
                                                    <a href="../user/payment.php?booking_id=<?= $b['id'] ?>" class="btn btn-sm btn-outline-primary py-0 px-2">Biên lai</a>
                                                <?php endif; ?>
                                                <?php if ($st !== 'cancelled'): ?>
                                                    <form method="POST" onsubmit="return confirm('Xác nhận hủy phiếu đặt #<?= $b['id'] ?>?');">
                                                        <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                                        <input type="hidden" name="current_page" value="<?= $currentPage ?>">
                                                        <input type="hidden" name="current_q" value="<?= htmlspecialchars($searchQuery) ?>">
                                                        <button name="action" value="cancel" class="btn btn-sm btn-outline-danger py-0 px-2 w-100">Hủy</button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-muted small text-center">—</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php if ($filteredCount > 0): ?>
                <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
                    <div class="small text-muted">
                        Hiển thị <strong><?= $fromRow ?> - <?= $toRow ?></strong> / <strong><?= $filteredCount ?></strong> phiếu
                        (Trang <?= $currentPage ?>/<?= $totalPages ?>)
                    </div>
                    <?php if ($totalPages > 1): ?>
                    <nav aria-label="Phân trang danh sách đặt phòng">
                        <ul class="pagination pagination-sm mb-0">
                            <li class="page-item <?= $currentPage <= 1 ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= htmlspecialchars(buildAdminPageUrl(max(1, $currentPage - 1), $searchQuery)) ?>">« Trước</a>
                            </li>
                            <?php
                            $startPage = max(1, $currentPage - 2);
                            $endPage   = min($totalPages, $currentPage + 2);
                            if ($startPage > 1): ?>
                                <li class="page-item">
                                    <a class="page-link" href="<?= htmlspecialchars(buildAdminPageUrl(1, $searchQuery)) ?>">1</a>
                                </li>
                                <?php if ($startPage > 2): ?>
                                    <li class="page-item disabled"><span class="page-link">...</span></li>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php for ($p = $startPage; $p <= $endPage; $p++): ?>
                                <li class="page-item <?= $p === $currentPage ? 'active' : '' ?>">
                                    <a class="page-link" href="<?= htmlspecialchars(buildAdminPageUrl($p, $searchQuery)) ?>"><?= $p ?></a>
                                </li>
                            <?php endfor; ?>

                            <?php if ($endPage < $totalPages): ?>
                                <?php if ($endPage < $totalPages - 1): ?>
                                    <li class="page-item disabled"><span class="page-link">...</span></li>
                                <?php endif; ?>
                                <li class="page-item">
                                    <a class="page-link" href="<?= htmlspecialchars(buildAdminPageUrl($totalPages, $searchQuery)) ?>"><?= $totalPages ?></a>
                                </li>
                            <?php endif; ?>

                            <li class="page-item <?= $currentPage >= $totalPages ? 'disabled' : '' ?>">
                                <a class="page-link" href="<?= htmlspecialchars(buildAdminPageUrl(min($totalPages, $currentPage + 1), $searchQuery)) ?>">Sau »</a>
                            </li>
                        </ul>
                    </nav>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="card shadow-sm border-primary">
                <div class="card-header bg-primary text-white fw-bold">
                    Cập Nhật Hình Ảnh Phòng Ngủ Thực Tế Cho Từng Căn Hộ (Upload File hoặc Dán Link)
                </div>
                <div class="card-body">
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="update_room_images" value="1">
                        <div class="mb-3">
                            <label class="form-label fw-bold small">Chọn căn hộ cần đổi ảnh:</label>
                            <select name="room_id" class="form-select form-select-sm fw-bold">
                                <?php foreach ($allRooms as $rm): ?>
                                    <option value="<?= $rm['id'] ?>"><?= htmlspecialchars($rm['room_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <div class="border rounded p-2 bg-white">
                                    <label class="form-label fw-bold small text-primary">1. Ảnh Phòng Ngủ Chính</label>
                                    <input type="file" name="file_main" class="form-control form-control-sm mb-1" accept="image/jpeg,image/png,image/webp,image/gif">
                                    <input type="url" name="url_main" class="form-control form-control-sm" placeholder="Hoặc dán link ảnh...">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="border rounded p-2 bg-white">
                                    <label class="form-label fw-bold small text-primary">2. Ảnh Không Gian / View</label>
                                    <input type="file" name="file_sub1" class="form-control form-control-sm mb-1" accept="image/jpeg,image/png,image/webp,image/gif">
                                    <input type="url" name="url_sub1" class="form-control form-control-sm" placeholder="Hoặc dán link ảnh...">
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="border rounded p-2 bg-white">
                                    <label class="form-label fw-bold small text-primary">3. Ảnh Nội Thất &amp; Bếp</label>
                                    <input type="file" name="file_sub2" class="form-control form-control-sm mb-1" accept="image/jpeg,image/png,image/webp,image/gif">
                                    <input type="url" name="url_sub2" class="form-control form-control-sm" placeholder="Hoặc dán link ảnh...">
                                </div>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary btn-sm fw-bold px-4">Lưu Hình Ảnh Căn Hộ</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card shadow-sm mb-4 border-warning">
                <div class="card-header bg-warning text-dark fw-bold small">
                    Đổi Ảnh Nền Biển Vũng Tàu &amp; Tòa Nhà The Sóng
                </div>
                <div class="card-body">
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="update_site_bg" value="1">
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Ảnh nền Bãi biển Vũng Tàu (Toàn trang):</label>
                            <input type="file" name="bg_beach" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp,image/gif">
                        </div>
                        <div class="mb-2">
                            <label class="form-label small fw-bold mb-1">Ảnh Banner Tòa nhà / Hồ bơi The Sóng:</label>
                            <input type="file" name="bg_building" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp,image/gif">
                        </div>
                        <button type="submit" class="btn btn-sm btn-dark w-100 fw-bold">Cập Nhật Ảnh Nền Website</button>
                    </form>
                </div>
            </div>

            <div class="card shadow-sm mb-4">
                <div class="card-header bg-white fw-bold">Thống Kê Lượt Đặt Theo Ngày</div>
                <div class="card-body p-0" style="max-height: 220px; overflow-y: auto;">
                    <table class="table table-bordered table-sm mb-0 text-center">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th>Ngày</th>
                                <th>Tổng phiếu</th>
                                <th>Đã xác nhận</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($dailyStats)): ?>
                                <tr><td colspan="3" class="text-muted py-2">Chưa có dữ liệu</td></tr>
                            <?php else: ?>
                                <?php foreach ($dailyStats as $date => $st): ?>
                                <tr>
                                    <td><?= date('d/m/Y', strtotime($date)) ?></td>
                                    <td><?= $st['total'] ?></td>
                                    <td class="text-success fw-bold"><?= $st['approved'] ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card shadow-sm">
                <div class="card-header bg-white fw-bold">Quỹ Căn Hộ The Sóng</div>
                <div class="card-body">
                    <table class="table table-bordered table-sm small mb-3">
                        <thead class="table-light">
                            <tr>
                                <th>Loại căn hộ</th>
                                <th>Tối đa</th>
                                <th>Giá/giờ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allRooms as $rm): ?>
                            <tr>
                                <td class="fw-semibold"><?= htmlspecialchars($rm['room_name']) ?></td>
                                <td><?= $rm['capacity'] ?> khách</td>
                                <td><?= number_format($rm['price_per_hour']) ?>đ</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <form method="POST" enctype="multipart/form-data" class="border-top pt-3">
                        <input type="hidden" name="add_room" value="1">
                        <div class="fw-bold small mb-2">Thêm căn hộ mới:</div>
                        <div class="mb-2">
                            <input type="text" name="room_name" class="form-control form-control-sm" minlength="2" maxlength="150" placeholder="VD: Căn 2PN Luxury (Tầng 30)" required>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-6">
                                <input type="number" name="capacity" class="form-control form-control-sm" min="1" max="50" placeholder="Số khách" value="6" required>
                            </div>
                            <div class="col-6">
                                <input type="number" name="price_per_hour" class="form-control form-control-sm" min="10000" max="50000000" step="1000" placeholder="Giá/giờ" value="280000" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <input type="file" name="new_room_file" class="form-control form-control-sm" accept="image/jpeg,image/png,image/webp,image/gif">
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary w-100">Thêm Căn Hộ</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
</body>
</html>