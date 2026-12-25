<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require_once '../config/database.php';
require_once '../includes/auth.php';
requireLogin();

try {
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS image_url VARCHAR(500) DEFAULT NULL");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS sub_image1 VARCHAR(500) DEFAULT NULL");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS sub_image2 VARCHAR(500) DEFAULT NULL");
    $pdo->exec("ALTER TABLE rooms ADD COLUMN IF NOT EXISTS gallery_json TEXT DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS customer_email VARCHAR(150) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS payment_status ENUM('unpaid','paid') DEFAULT 'unpaid'");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS payment_method VARCHAR(50) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS transaction_code VARCHAR(50) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS paid_at DATETIME DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS created_at DATETIME DEFAULT CURRENT_TIMESTAMP");

    // Tự động hủy các phiếu chờ thanh toán đã quá hạn 15 phút để giải phóng phòng
    $pdo->exec("
        UPDATE bookings
        SET status = 'cancelled'
        WHERE (status IS NULL OR status = 'pending')
          AND (payment_status IS NULL OR payment_status != 'paid')
          AND created_at IS NOT NULL
          AND TIMESTAMPDIFF(SECOND, created_at, NOW()) >= 900
    ");
} catch (Exception $e) {}

function getBookingDateTimeRange($bookingDate, $startTime, $endTime) {
    $sNorm   = substr($startTime, 0, 5) . ':00';
    $eNorm   = substr($endTime, 0, 5) . ':00';
    $startDT = $bookingDate . ' ' . $sNorm;
    if (strtotime($eNorm) <= strtotime($sNorm)) {
        $endDT = date('Y-m-d', strtotime($bookingDate . ' +1 day')) . ' ' . $eNorm;
    } else {
        $endDT = $bookingDate . ' ' . $eNorm;
    }
    return [$startDT, $endDT];
}

// Xử lý khách hàng tự hủy phiếu chưa thanh toán
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_my_booking_id'])) {
    $cancelId = (int)$_POST['cancel_my_booking_id'];
    if ($cancelId > 0) {
        $stmtCancel = $pdo->prepare("
            UPDATE bookings
            SET status = 'cancelled'
            WHERE id = ?
              AND user_id = ?
              AND (status IS NULL OR status = 'pending')
              AND (payment_status IS NULL OR payment_status != 'paid')
        ");
        $stmtCancel->execute([$cancelId, $_SESSION['user_id']]);
    }
    header("Location: book.php?msg=cancelled");
    exit;
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $room_id        = (int)($_POST['room_id'] ?? 0);
    $customer_name  = trim($_POST['customer_name'] ?? '');
    $customer_phone = trim($_POST['customer_phone'] ?? '');
    $customer_email = trim($_POST['customer_email'] ?? '');
    $booking_date   = trim($_POST['booking_date'] ?? '');
    $start_time     = trim($_POST['start_time'] ?? '');
    $end_time       = trim($_POST['end_time'] ?? '');
    $services       = is_array($_POST['services'] ?? null) ? $_POST['services'] : [];

    if ($room_id <= 0) {
        $errors[] = "Vui lòng chọn căn hộ hợp lệ.";
    } else {
        $chkRoom = $pdo->prepare("SELECT id FROM rooms WHERE id = ?");
        $chkRoom->execute([$room_id]);
        if (!$chkRoom->fetch()) {
            $errors[] = "Căn hộ bạn chọn không tồn tại trong hệ thống.";
        }
    }

    if (mb_strlen($customer_name) < 2) {
        $errors[] = "Vui lòng nhập đầy đủ họ tên khách nhận phòng (ít nhất 2 ký tự).";
    }
    if (!preg_match('/^0[0-9]{9,10}$/', $customer_phone)) {
        $errors[] = "Số điện thoại không hợp lệ (phải bắt đầu bằng số 0 và gồm 10 - 11 chữ số).";
    }
    if (empty($customer_email) || !filter_var($customer_email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Vui lòng nhập địa chỉ Email hợp lệ để nhận biên lai.";
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $booking_date) || !strtotime($booking_date)) {
        $errors[] = "Ngày nhận phòng không hợp lệ.";
    }
    if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start_time) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end_time)) {
        $errors[] = "Khung giờ Check-in / Check-out không hợp lệ.";
    }

    if (empty($errors)) {
        if ($booking_date < date('Y-m-d')) {
            $errors[] = "Ngày nhận phòng không được nhỏ hơn ngày hiện tại.";
        } elseif ($booking_date === date('Y-m-d') && strtotime($booking_date . ' ' . $start_time) <= time()) {
            $errors[] = "Giờ Check-in phải lớn hơn giờ hiện tại (" . date('H:i') . ").";
        }
    }

    if (empty($errors)) {
        [$newStartDT, $newEndDT] = getBookingDateTimeRange($booking_date, $start_time, $end_time);

        $sqlCheck = "
            SELECT COUNT(*) FROM bookings
            WHERE room_id = :room_id
              AND (status IS NULL OR status != 'cancelled')
              AND TIMESTAMP(booking_date, start_time) < :new_end
              AND TIMESTAMP(
                    IF(end_time <= start_time, DATE_ADD(booking_date, INTERVAL 1 DAY), booking_date),
                    end_time
                  ) > :new_start
        ";
        $stmtCheck = $pdo->prepare($sqlCheck);
        $stmtCheck->execute([
            ':room_id'   => $room_id,
            ':new_start' => $newStartDT,
            ':new_end'   => $newEndDT
        ]);

        if ($stmtCheck->fetchColumn() > 0) {
            $errors[] = "Căn hộ này đã có khách đặt/giữ chỗ trong khung giờ bạn chọn. Vui lòng chọn căn khác hoặc đổi ngày/giờ!";
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $stmtLock = $pdo->prepare("SELECT id FROM rooms WHERE id = ? FOR UPDATE");
            $stmtLock->execute([$room_id]);

            $stmtRecheck = $pdo->prepare($sqlCheck);
            $stmtRecheck->execute([
                ':room_id'   => $room_id,
                ':new_start' => $newStartDT,
                ':new_end'   => $newEndDT
            ]);

            if ($stmtRecheck->fetchColumn() > 0) {
                $pdo->rollBack();
                $errors[] = "Căn hộ này vừa có khách khác đặt mất trong khung giờ bạn chọn. Vui lòng chọn căn khác hoặc đổi giờ!";
            } else {
                $stmtInsert = $pdo->prepare("
                    INSERT INTO bookings (user_id, room_id, customer_name, customer_phone, customer_email, booking_date, start_time, end_time, created_at)
                    VALUES (:uid, :rid, :cname, :cphone, :cemail, :bdate, :stime, :etime, NOW())
                ");
                $stmtInsert->execute([
                    ':uid'    => $_SESSION['user_id'],
                    ':rid'    => $room_id,
                    ':cname'  => $customer_name,
                    ':cphone' => $customer_phone,
                    ':cemail' => $customer_email,
                    ':bdate'  => $booking_date,
                    ':stime'  => $start_time,
                    ':etime'  => $end_time
                ]);
                $booking_id = $pdo->lastInsertId();

                if (!empty($services)) {
                    $validSrvIds = $pdo->query("SELECT id FROM services")->fetchAll(PDO::FETCH_COLUMN);
                    $stmtSrv = $pdo->prepare("INSERT INTO booking_services (booking_id, service_id) VALUES (?, ?)");
                    foreach ($services as $srv_id) {
                        $sid = (int)$srv_id;
                        if (in_array($sid, $validSrvIds, false)) {
                            $stmtSrv->execute([$booking_id, $sid]);
                        }
                    }
                }
                $pdo->commit();

                header("Location: payment.php?booking_id=" . $booking_id);
                exit;
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = "Lỗi hệ thống: " . $e->getMessage();
        }
    }
}

$nowHour  = (int)date('H');
$todayStr = date('Y-m-d');
$tomorrowStr = date('Y-m-d', strtotime('+1 day'));

if ($nowHour < 14) {
    $defaultDate  = $todayStr;
    $defaultStart = 14;
    $defaultEnd   = 18;
} elseif ($nowHour < 22) {
    $defaultDate  = $todayStr;
    $defaultStart = $nowHour + 1;
    $defaultEnd   = min(23, $defaultStart + 2);
} else {
    $defaultDate  = $tomorrowStr;
    $defaultStart = 14;
    $defaultEnd   = 18;
}

$selectedServices = array_map('intval', is_array($_POST['services'] ?? null) ? $_POST['services'] : []);

$rooms       = $pdo->query("SELECT * FROM rooms ORDER BY id ASC")->fetchAll();
$allServices = $pdo->query("SELECT * FROM services")->fetchAll();

$myBookings = $pdo->prepare("
    SELECT b.*, r.room_name, r.price_per_hour,
           GROUP_CONCAT(s.service_name SEPARATOR ', ') AS srv_list
    FROM bookings b
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN booking_services bs ON b.id = bs.booking_id
    LEFT JOIN services s ON bs.service_id = s.id
    WHERE b.user_id = ?
    GROUP BY b.id
    ORDER BY b.id DESC
");
$myBookings->execute([$_SESSION['user_id']]);
$history = $myBookings->fetchAll();

$uploadDir  = dirname(__DIR__) . '/uploads/';
$bgBeachUrl = file_exists($uploadDir . 'bg_vungtau.jpg')
    ? '../uploads/bg_vungtau.jpg?v=' . filemtime($uploadDir . 'bg_vungtau.jpg')
    : 'https://images.unsplash.com/photo-1507525428034-b723cf961d3e?auto=format&fit=crop&w=2000&q=90';

$bannerTheSongUrl = file_exists($uploadDir . 'banner_thesong.jpg')
    ? '../uploads/banner_thesong.jpg?v=' . filemtime($uploadDir . 'banner_thesong.jpg')
    : 'https://images.unsplash.com/photo-1582719508461-905c673771fd?auto=format&fit=crop&w=2000&q=90';

$roomSpecs = [
    0 => [
        'view_tag' => 'Mã 30.46 • Tầng 30',
        'area'     => '45m² (Studio)',
        'bed'      => '1 Giường 1m8 + Sofa Bed',
        'desc'     => 'Hình ảnh thực tế Căn hộ Studio mã 30.46 tại The Sóng Vũng Tàu: đầy đủ giường đôi lớn, sofa bed, bếp nấu ăn, máy giặt và ban công thoáng mát.'
    ],
    1 => [
        'view_tag' => 'Mã 26.28 • Tầng 26',
        'area'     => '53m² (Premium 1PN+)',
        'bed'      => '1 Phòng ngủ + 1 Phòng phụ',
        'desc'     => 'Hình ảnh thực tế Căn hộ 26.28 loại 53m² tại The Sóng: gồm phòng ngủ chính cửa kính lớn, khu vực giường phụ, phòng khách có ban công ngắm cảnh.'
    ],
    2 => [
        'view_tag' => 'Mã 07.23 • Trực Diện Biển',
        'area'     => '72m² (Luxury 2PN+)',
        'bed'      => '3 Giường (1m8, 1m6, 1m4)',
        'desc'     => 'Hình ảnh thực tế Căn hộ 07.23 loại Luxury 72m² tại The Sóng: ban công và cửa sổ phòng ngủ nhìn trực diện ra biển Bãi Sau Vũng Tàu, 2 phòng tắm (có bồn tắm nằm).'
    ],
    3 => [
        'view_tag' => 'Mã 10.19 • VIP 122m² Biển',
        'area'     => '122m² (President 3PN)',
        'bed'      => '3 Phòng ngủ Master + Sofa Bed',
        'desc'     => 'Hình ảnh thực tế Căn VIP 10.19 diện tích 122m² lớn nhất tại The Sóng: 3 phòng ngủ rộng mở tầm nhìn trực diện biển Vũng Tàu, phòng khách 40m².'
    ]
];

function filterRealRoomPhotos($gal) {
    if (!is_array($gal)) return [];
    $clean = [];
    foreach ($gal as $url) {
        $u = strtolower($url);
        if (strpos($u, 'hotline') !== false || strpos($u, 'banner') !== false || strpos($u, 'thuc-nhan') !== false) continue;
        $clean[] = $url;
    }
    if (count($clean) >= 5) {
        return array_values(array_merge([$clean[0]], array_slice($clean, 3)));
    }
    return array_values($clean);
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Đặt căn hộ - The Sóng Apartment Vũng Tàu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-image: linear-gradient(rgba(12, 24, 46, 0.58), rgba(12, 24, 46, 0.75)),
                              url('<?= $bgBeachUrl ?>');
            background-size: cover;
            background-position: center;
            background-attachment: fixed;
            min-height: 100vh;
        }
        .hero-thesong {
            background-image: linear-gradient(rgba(0, 0, 0, 0.4), rgba(0, 0, 0, 0.65)),
                              url('<?= $bannerTheSongUrl ?>');
            background-size: cover;
            background-position: center;
            border-radius: 10px;
            padding: 28px 24px;
            color: #fff;
            border: 1px solid rgba(255,255,255,0.25);
        }
        .apt-tab {
            cursor: pointer;
            border: 2px solid transparent;
            border-radius: 8px;
            overflow: hidden;
            background: #fff;
            transition: all 0.2s;
            position: relative;
        }
        .apt-tab:hover { transform: translateY(-3px); }
        .apt-tab.active {
            border-color: #ffc107;
            box-shadow: 0 0 0 3px rgba(255, 193, 7, 0.55);
        }
        .apt-tab .card-main-img {
            height: 135px;
            width: 100%;
            object-fit: cover;
            image-rendering: -webkit-optimize-contrast;
        }
        .view-badge {
            position: absolute;
            top: 6px;
            left: 6px;
            background: rgba(0, 0, 0, 0.78);
            color: #ffc107;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 3px 8px;
            border-radius: 4px;
        }
        .mini-strip img {
            height: 46px;
            width: 100%;
            object-fit: cover;
            border-radius: 3px;
            image-rendering: -webkit-optimize-contrast;
        }
        .main-bedroom-img {
            width: 100%;
            height: 380px;
            object-fit: cover;
            border-radius: 8px;
            border: 1px solid #dee2e6;
            image-rendering: -webkit-optimize-contrast;
            background: #000;
        }
        .thumb-img {
            width: 100%;
            height: 76px;
            object-fit: cover;
            border-radius: 6px;
            cursor: pointer;
            border: 2px solid transparent;
            opacity: 0.82;
            transition: all 0.15s;
            image-rendering: -webkit-optimize-contrast;
        }
        .thumb-img:hover, .thumb-img.active {
            opacity: 1;
            border-color: #0d6efd;
            transform: scale(1.03);
        }
    </style>
</head>
<body>

<nav class="navbar navbar-expand-lg navbar-dark bg-dark border-bottom border-secondary mb-4 shadow">
    <div class="container">
        <a class="navbar-brand fw-bold text-warning" href="book.php">THE SÓNG VŨNG TÀU - HOMESTAY</a>
        <div class="d-flex align-items-center gap-3">
            <span class="text-white small">Khách hàng: <strong><?= htmlspecialchars($_SESSION['full_name']) ?></strong></span>
            <?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
                <a href="../admin/bookings.php" class="btn btn-sm btn-warning fw-bold">Trang Quản Lý</a>
            <?php endif; ?>
            <a href="../auth/logout.php" class="btn btn-sm btn-outline-light">Đăng xuất</a>
        </div>
    </div>
</nav>

<div class="container pb-5">
    <div class="hero-thesong mb-4 shadow">
        <div class="row align-items-center">
            <div class="col-md-8">
                <span class="badge bg-warning text-dark mb-2">28 Thi Sách, Phường Thắng Tam, TP. Vũng Tàu</span>
                <h3 class="fw-bold mb-1">Hệ Thống Đặt Căn Hộ Nghỉ Dưỡng The Sóng Vũng Tàu</h3>
                <p class="mb-0 small text-light">
                    Cam kết đúng mã căn, đúng hình ảnh thực tế tại tòa nhà The Sóng • Miễn phí hồ bơi vô cực tầng 36 &amp; phòng xông hơi.
                </p>
            </div>
            <div class="col-md-4 text-md-end mt-3 mt-md-0">
                <span class="badge bg-light text-dark p-2">Hotline Booking: 0901.337.955</span>
            </div>
        </div>
    </div>

    <?php if (isset($_GET['msg']) && $_GET['msg'] === 'cancelled'): ?>
        <div class="alert alert-success py-2 small shadow-sm">
            Đã hủy phiếu đặt phòng chưa thanh toán thành công. Bạn có thể đặt lại khung giờ mới.
        </div>
    <?php endif; ?>

    <div class="mb-2 text-white fw-bold small">CHỌN MÃ CĂN HỘ ĐỂ XEM ALBUM ẢNH GỐC CHỤP THỰC TẾ TẠI THE SÓNG:</div>
    <div class="row g-3 mb-4">
        <?php foreach ($rooms as $idx => $r):
            $spec   = $roomSpecs[$idx % count($roomSpecs)];
            $rawGal = !empty($r['gallery_json']) ? json_decode($r['gallery_json'], true) : [];
            $gal    = filterRealRoomPhotos($rawGal);
            $mImg   = $gal[0] ?? ($r['image_url'] ?: 'https://images.unsplash.com/photo-1522771739844-6a9f6d5f14af?w=1200');
            $s1Img  = $gal[1] ?? $mImg;
            $s2Img  = $gal[2] ?? $mImg;
        ?>
        <div class="col-6 col-md-3">
            <div class="apt-tab shadow-sm <?= $idx === 0 ? 'active' : '' ?>"
                 id="aptTab<?= $r['id'] ?>"
                 onclick="chooseRoomById(<?= $r['id'] ?>)">
                <span class="view-badge"><?= htmlspecialchars($spec['view_tag']) ?></span>
                <img src="<?= htmlspecialchars($mImg) ?>" class="card-main-img" alt="Ảnh thực tế The Sóng">
                <div class="row g-1 px-2 pt-1 mini-strip">
                    <div class="col-6"><img src="<?= htmlspecialchars($s1Img) ?>" alt="Góc 1"></div>
                    <div class="col-6"><img src="<?= htmlspecialchars($s2Img) ?>" alt="Góc 2"></div>
                </div>
                <div class="p-2">
                    <div class="fw-bold small text-dark text-truncate"><?= htmlspecialchars($r['room_name']) ?></div>
                    <div class="d-flex justify-content-between align-items-center mt-1">
                        <span class="badge bg-secondary" style="font-size: 0.7rem;"><?= $r['capacity'] ?> khách</span>
                        <span class="text-danger fw-bold small"><?= number_format($r['price_per_hour']) ?>đ/h</span>
                    </div>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card shadow border-0">
                <div class="card-header bg-primary text-white fw-bold">
                    Phiếu Đăng Ký Đặt Căn Hộ The Sóng
                </div>
                <div class="card-body">
                    <?php if ($errors): ?>
                        <div class="alert alert-danger py-2 small"><?= implode('<br>', $errors) ?></div>
                    <?php endif; ?>

                    <form method="POST">
                        <div class="mb-3">
                            <label class="form-label fw-bold small">Chọn mã căn hộ</label>
                            <select name="room_id" id="roomSelect" class="form-select fw-semibold" required onchange="onSelectRoomChange()">
                                <?php foreach ($rooms as $idx => $r):
                                    $spec   = $roomSpecs[$idx % count($roomSpecs)];
                                    $rawGal = !empty($r['gallery_json']) ? json_decode($r['gallery_json'], true) : [];
                                    $gal    = filterRealRoomPhotos($rawGal);
                                    if (empty($gal)) {
                                        $gal = array_values(array_filter([$r['image_url'], $r['sub_image1'], $r['sub_image2']]));
                                    }
                                ?>
                                    <option value="<?= $r['id'] ?>"
                                            <?= (isset($_POST['room_id']) && (int)$_POST['room_id'] === (int)$r['id']) ? 'selected' : '' ?>
                                            data-price="<?= $r['price_per_hour'] ?>"
                                            data-name="<?= htmlspecialchars($r['room_name']) ?>"
                                            data-capacity="<?= $r['capacity'] ?>"
                                            data-gallery="<?= htmlspecialchars(json_encode($gal), ENT_QUOTES, 'UTF-8') ?>"
                                            data-area="<?= htmlspecialchars($spec['area']) ?>"
                                            data-bed="<?= htmlspecialchars($spec['bed']) ?>"
                                            data-desc="<?= htmlspecialchars($spec['desc']) ?>">
                                        <?= htmlspecialchars($r['room_name']) ?> (<?= $r['capacity'] ?> khách - <?= number_format($r['price_per_hour']) ?>đ/h)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label fw-bold small">Họ tên khách nhận phòng</label>
                                <input type="text" name="customer_name" class="form-control" minlength="2" maxlength="100" value="<?= htmlspecialchars($_POST['customer_name'] ?? $_SESSION['full_name']) ?>" required>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label fw-bold small">Số điện thoại (Zalo)</label>
                                <input type="text" name="customer_phone" class="form-control" pattern="^0[0-9]{9,10}$" title="Số điện thoại bắt đầu bằng 0 và gồm 10-11 chữ số" placeholder="VD: 0901234567" value="<?= htmlspecialchars($_POST['customer_phone'] ?? '') ?>" required>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Email nhận biên lai thanh toán (Gmail)</label>
                            <input type="email" name="customer_email" class="form-control" placeholder="Nhập Gmail để nhận biên lai..." value="<?= htmlspecialchars($_POST['customer_email'] ?? ($_SESSION['email'] ?? '')) ?>" required>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Ngày nhận phòng</label>
                            <input type="date" name="booking_date" id="bookingDate" class="form-control" min="<?= $todayStr ?>" value="<?= htmlspecialchars($_POST['booking_date'] ?? $defaultDate) ?>" required>
                        </div>

                        <div class="mb-2">
                            <label class="form-label fw-bold small d-block">Hình thức thuê</label>
                            <div class="btn-group w-100" role="group">
                                <input type="radio" class="btn-check" name="stay_type" id="typeHourly" checked onchange="setStayType('hourly')">
                                <label class="btn btn-outline-primary btn-sm fw-semibold" for="typeHourly">Thuê theo giờ (Trong ngày)</label>

                                <input type="radio" class="btn-check" name="stay_type" id="typeOvernight" onchange="setStayType('overnight')">
                                <label class="btn btn-outline-primary btn-sm fw-semibold" for="typeOvernight">Ở qua đêm (14:00 - 12:00)</label>
                            </div>
                        </div>

                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <label class="form-label fw-bold small">Giờ Check-in</label>
                                <select name="start_time" id="startTime" class="form-select" required onchange="calcTotal()">
                                    <?php
                                    $selStart = $_POST['start_time'] ?? sprintf('%02d:00', $defaultStart);
                                    for ($h = 0; $h <= 23; $h++):
                                        $timeVal = sprintf('%02d:00', $h);
                                    ?>
                                        <option value="<?= $timeVal ?>" <?= $timeVal === $selStart ? 'selected' : '' ?>><?= $timeVal ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                            <div class="col-6">
                                <label class="form-label fw-bold small">Giờ Check-out</label>
                                <select name="end_time" id="endTime" class="form-select" required onchange="calcTotal()">
                                    <?php
                                    $selEnd = $_POST['end_time'] ?? sprintf('%02d:00', $defaultEnd);
                                    for ($h = 0; $h <= 23; $h++):
                                        $timeVal = sprintf('%02d:00', $h);
                                    ?>
                                        <option value="<?= $timeVal ?>" <?= $timeVal === $selEnd ? 'selected' : '' ?>><?= $timeVal ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small">Dịch vụ đăng ký thêm tại The Sóng</label>
                            <div class="border rounded p-2 bg-light">
                                <?php foreach ($allServices as $s): ?>
                                    <div class="form-check">
                                        <input class="form-check-input srv-check" type="checkbox" name="services[]"
                                               value="<?= $s['id'] ?>" data-price="<?= $s['price'] ?>"
                                               id="srv<?= $s['id'] ?>"
                                               <?= in_array((int)$s['id'], $selectedServices, true) ? 'checked' : '' ?>
                                               onchange="calcTotal()">
                                        <label class="form-check-label small" for="srv<?= $s['id'] ?>">
                                            <?= htmlspecialchars($s['service_name']) ?> (+<?= number_format($s['price']) ?>đ)
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="alert alert-warning py-2 d-flex justify-content-between align-items-center mb-3">
                            <span class="small fw-bold text-dark" id="durationText">Tạm tính:</span>
                            <strong class="text-danger fs-5" id="totalPrice">0đ</strong>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 fw-bold py-2">GỬI YÊU CẦU &amp; THANH TOÁN</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card shadow border-0 mb-4">
                <div class="card-header bg-dark text-white d-flex justify-content-between align-items-center">
                    <span class="fw-bold" id="previewTitle">Hình Ảnh Thực Tế Căn Hộ</span>
                    <span class="badge bg-warning text-dark" id="previewPrice">180,000đ/giờ</span>
                </div>
                <div class="card-body">
                    <img src="" id="mainPreviewImg" class="main-bedroom-img mb-2" alt="Ảnh thực tế căn hộ The Sóng">

                    <div class="small fw-bold text-secondary mb-1">Bấm vào từng ảnh nhỏ bên dưới để xem các phòng &amp; góc view thực tế:</div>
                    <div class="row g-2 mb-3" id="thumbnailContainer"></div>

                    <div class="row g-2 text-center mb-2">
                        <div class="col-4">
                            <div class="border rounded py-2 bg-light small">
                                <div class="text-muted" style="font-size: 0.75rem;">Diện tích</div>
                                <strong id="previewArea">53m²</strong>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="border rounded py-2 bg-light small">
                                <div class="text-muted" style="font-size: 0.75rem;">Bố trí phòng &amp; giường</div>
                                <strong id="previewBed">2 Phòng ngủ</strong>
                            </div>
                        </div>
                        <div class="col-4">
                            <div class="border rounded py-2 bg-light small">
                                <div class="text-muted" style="font-size: 0.75rem;">Sức chứa</div>
                                <strong id="previewCap">4 khách</strong>
                            </div>
                        </div>
                    </div>
                    <p class="small text-secondary mb-0" id="previewDesc"></p>
                </div>
            </div>

            <div class="card shadow border-0">
                <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center">
                    <span>Lịch Sử Đặt Căn Hộ Của Bạn</span>
                    <span class="badge bg-primary"><?= count($history) ?> phiếu</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-hover mb-0 align-middle">
                            <thead class="table-light small">
                                <tr>
                                    <th>Mã</th>
                                    <th>Căn hộ</th>
                                    <th>Ngày &amp; Khung giờ</th>
                                    <th>Dịch vụ kèm</th>
                                    <th>Trạng thái &amp; Thanh toán</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($history)): ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted py-4">Bạn chưa có phiếu đặt căn hộ nào.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($history as $h):
                                        $row         = array_change_key_case($h, CASE_LOWER);
                                        $st          = $row['status'] ?? 'pending';
                                        $isPaid      = (($row['payment_status'] ?? 'unpaid') === 'paid');
                                        $isCancelled = ($st === 'cancelled');
                                        $payUrl      = 'payment.php?booking_id=' . (int)$h['id'];
                                    ?>
                                    <tr <?= !$isCancelled ? 'style="cursor: pointer;" onclick="window.location.href=\'' . $payUrl . '\'" title="Bấm để thanh toán / xem biên lai"' : '' ?>>
                                        <td class="fw-bold">#<?= $h['id'] ?></td>
                                        <td class="fw-semibold"><?= htmlspecialchars($h['room_name']) ?></td>
                                        <td>
                                            <?= date('d/m/Y', strtotime($h['booking_date'])) ?><br>
                                            <small class="text-muted"><?= substr($h['start_time'], 0, 5) ?> - <?= substr($h['end_time'], 0, 5) ?></small>
                                        </td>
                                        <td class="small"><?= htmlspecialchars($h['srv_list'] ?? 'Không có') ?></td>
                                        <td>
                                            <?php if ($isCancelled): ?>
                                                <span class="badge bg-danger">Đã hủy</span>
                                            <?php elseif ($isPaid || $st === 'approved'): ?>
                                                <span class="badge bg-success">Đã xác nhận</span><br>
                                                <a href="<?= $payUrl ?>" class="small text-decoration-none">Xem biên lai</a>
                                            <?php else: ?>
                                                <div class="d-flex flex-wrap gap-1 align-items-center">
                                                    <a href="<?= $payUrl ?>" class="btn btn-sm btn-warning fw-bold py-0 px-2" onclick="event.stopPropagation()">
                                                        Thanh toán →
                                                    </a>
                                                    <form method="POST" class="d-inline" onclick="event.stopPropagation()" onsubmit="return confirm('Xác nhận hủy phiếu đặt #<?= (int)$h['id'] ?>?');">
                                                        <input type="hidden" name="cancel_my_booking_id" value="<?= (int)$h['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Hủy</button>
                                                    </form>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const TODAY_STR    = '<?= $todayStr ?>';
const TOMORROW_STR = '<?= $tomorrowStr ?>';
const CURRENT_HOUR = <?= $nowHour ?>;

function toFullHDUrl(url) {
    if (!url) return '';
    return url.replace(/-\d+x\d+(?=\.(jpg|jpeg|png|webp)$)/i, '');
}

function chooseRoomById(roomId) {
    const sel = document.getElementById('roomSelect');
    sel.value = roomId;
    onSelectRoomChange();
}

function onSelectRoomChange() {
    const sel = document.getElementById('roomSelect');
    if (!sel || sel.options.length === 0) return;
    const opt = sel.options[sel.selectedIndex];

    document.querySelectorAll('.apt-tab').forEach(t => t.classList.remove('active'));
    const activeTab = document.getElementById('aptTab' + opt.value);
    if (activeTab) activeTab.classList.add('active');

    document.getElementById('previewTitle').innerText = opt.dataset.name;
    document.getElementById('previewPrice').innerText = Number(opt.dataset.price).toLocaleString('vi-VN') + 'đ/giờ';

    let gallery = [];
    try {
        gallery = JSON.parse(opt.dataset.gallery || '[]');
    } catch (e) {}

    const mainImg  = document.getElementById('mainPreviewImg');
    const thumbBox = document.getElementById('thumbnailContainer');
    thumbBox.innerHTML = '';

    if (gallery.length > 0) {
        const firstHD = toFullHDUrl(gallery[0]);
        mainImg.src = firstHD;
        mainImg.onerror = function() { this.onerror = null; this.src = gallery[0]; };

        gallery.forEach((imgUrl, idx) => {
            const hdUrl = toFullHDUrl(imgUrl);
            const col   = document.createElement('div');
            col.className = 'col-3 col-sm-2';
            const imgEl = document.createElement('img');
            imgEl.src = hdUrl;
            imgEl.dataset.fallback = imgUrl;
            imgEl.className = 'thumb-img ' + (idx === 0 ? 'active' : '');
            imgEl.alt = 'Ảnh ' + (idx + 1);
            imgEl.onerror = function() { this.onerror = null; this.src = this.dataset.fallback; };
            imgEl.onclick = function() { swapMainImage(this); };
            col.appendChild(imgEl);
            thumbBox.appendChild(col);
        });
    }

    document.getElementById('previewArea').innerText = opt.dataset.area;
    document.getElementById('previewBed').innerText  = opt.dataset.bed;
    document.getElementById('previewCap').innerText  = opt.dataset.capacity + ' khách';
    document.getElementById('previewDesc').innerText = opt.dataset.desc;

    calcTotal();
}

function swapMainImage(thumbEl) {
    const mainImg = document.getElementById('mainPreviewImg');
    mainImg.src = toFullHDUrl(thumbEl.src);
    document.querySelectorAll('.thumb-img').forEach(img => img.classList.remove('active'));
    thumbEl.classList.add('active');
}

function setStayType(type) {
    const startEl = document.getElementById('startTime');
    const endEl   = document.getElementById('endTime');
    const dateEl  = document.getElementById('bookingDate');

    if (type === 'overnight') {
        startEl.value = '14:00';
        endEl.value   = '12:00';
        // Nếu đã quá 14:00 hôm nay thì tự đẩy ngày nhận phòng sang ngày mai
        if (dateEl && dateEl.value === TODAY_STR && CURRENT_HOUR >= 14) {
            dateEl.value = TOMORROW_STR;
        }
    } else {
        startEl.value = '<?= sprintf('%02d:00', $defaultStart) ?>';
        endEl.value   = '<?= sprintf('%02d:00', $defaultEnd) ?>';
    }
    calcTotal();
}

function calcTotal() {
    const sel = document.getElementById('roomSelect');
    if (!sel || sel.options.length === 0) return;
    const price = parseFloat(sel.options[sel.selectedIndex].dataset.price || 0);
    const s     = document.getElementById('startTime').value;
    const e     = document.getElementById('endTime').value;

    let hours       = 0;
    let isOvernight = false;

    if (s && e) {
        const [sh, sm] = s.split(':').map(Number);
        const [eh, em] = e.split(':').map(Number);
        hours = (eh + em / 60) - (sh + sm / 60);
        if (hours <= 0) {
            hours += 24;
            isOvernight = true;
        }
    }

    const rHourly    = document.getElementById('typeHourly');
    const rOvernight = document.getElementById('typeOvernight');
    if (rHourly && rOvernight) {
        rOvernight.checked = isOvernight;
        rHourly.checked    = !isOvernight;
    }

    let srv = 0;
    document.querySelectorAll('.srv-check:checked').forEach(c => srv += parseFloat(c.dataset.price || 0));
    const total = Math.round(hours * price + srv);

    const modeLabel = isOvernight ? 'Qua đêm' : 'Trong ngày';
    document.getElementById('durationText').innerText = `Tạm tính (${hours.toFixed(1).replace('.0', '')} giờ - ${modeLabel}):`;
    document.getElementById('totalPrice').innerText   = total.toLocaleString('vi-VN') + 'đ';
}

onSelectRoomChange();
</script>
</body>
</html>