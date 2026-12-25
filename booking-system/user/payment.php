<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
require_once '../config/database.php';
require_once '../includes/auth.php';
require_once '../includes/mailer.php';
requireLogin();

try {
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS payment_status ENUM('unpaid','paid') DEFAULT 'unpaid'");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS payment_method VARCHAR(50) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS transaction_code VARCHAR(50) DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS paid_at DATETIME DEFAULT NULL");
    $pdo->exec("ALTER TABLE bookings ADD COLUMN IF NOT EXISTS created_at DATETIME DEFAULT CURRENT_TIMESTAMP");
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

$booking_id = (int)($_GET['booking_id'] ?? $_POST['booking_id'] ?? 0);
if ($booking_id <= 0) {
    header("Location: book.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT b.*, r.room_name, r.price_per_hour,
           GROUP_CONCAT(s.service_name SEPARATOR ', ') AS srv_list,
           COALESCE(SUM(s.price), 0) AS srv_total,
           IF(b.created_at IS NULL, 0, TIMESTAMPDIFF(SECOND, b.created_at, NOW())) AS elapsed_seconds
    FROM bookings b
    JOIN rooms r ON b.room_id = r.id
    LEFT JOIN booking_services bs ON b.id = bs.booking_id
    LEFT JOIN services s ON bs.service_id = s.id
    WHERE b.id = ?
    GROUP BY b.id
");
$stmt->execute([$booking_id]);
$booking = $stmt->fetch();

if (!$booking || ($booking['user_id'] != $_SESSION['user_id'] && ($_SESSION['role'] ?? '') !== 'admin')) {
    header("Location: book.php");
    exit;
}

$hours = (strtotime($booking['end_time']) - strtotime($booking['start_time'])) / 3600;
if ($hours <= 0) {
    $hours += 24;
}
$roomCost   = round($hours * $booking['price_per_hour']);
$srvCost    = round($booking['srv_total']);
$totalPrice = $roomCost + $srvCost;

[$curStartDT, $curEndDT] = getBookingDateTimeRange($booking['booking_date'], $booking['start_time'], $booking['end_time']);

// Chỉ kiểm tra trùng với các phiếu CHƯA bị hủy và đã xác nhận / thanh toán
$sqlConflict = "
    SELECT id FROM bookings
    WHERE room_id = :room_id
      AND id != :current_id
      AND (status IS NULL OR status != 'cancelled')
      AND (status = 'approved' OR payment_status = 'paid')
      AND TIMESTAMP(booking_date, start_time) < :new_end
      AND TIMESTAMP(
            IF(end_time <= start_time, DATE_ADD(booking_date, INTERVAL 1 DAY), booking_date),
            end_time
          ) > :new_start
    LIMIT 1
";

$isPaid         = (($booking['payment_status'] ?? 'unpaid') === 'paid');
$isCancelled    = (($booking['status'] ?? 'pending') === 'cancelled');
$elapsedSeconds = max(0, (int)($booking['elapsed_seconds'] ?? 0));
$remainingSec   = max(0, 900 - $elapsedSeconds);
$isExpired      = false;

// Nếu đơn chưa thanh toán đã quá 15 phút -> tự hủy để nhả phòng
if (!$isPaid && !$isCancelled && $elapsedSeconds >= 900) {
    $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")->execute([$booking_id]);
    $isCancelled = true;
    $isExpired   = true;
}

$isSlotTaken = false;
if (!$isPaid && !$isCancelled) {
    $stmtConf = $pdo->prepare($sqlConflict);
    $stmtConf->execute([
        ':room_id'    => $booking['room_id'],
        ':current_id' => $booking_id,
        ':new_start'  => $curStartDT,
        ':new_end'    => $curEndDT
    ]);
    if ($stmtConf->fetch()) {
        $isSlotTaken = true;
    }
}

$payErrors      = [];
$selectedMethod = 'VietQR';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_payment'])) {
    $method = trim($_POST['payment_method'] ?? 'VietQR');
    if (!in_array($method, ['VietQR', 'Ví MoMo', 'Thẻ ATM/Visa'], true)) {
        $method = 'VietQR';
    }
    $selectedMethod = $method;

    if ($isExpired) {
        $payErrors[] = "Phiên thanh toán đã hết hạn (quá 15 phút). Vui lòng đặt lại phiếu mới.";
    } elseif ($isCancelled) {
        $payErrors[] = "Phiếu đặt phòng này đã bị hủy nên không thể thanh toán.";
    }

    // Validate dữ liệu thẻ ngân hàng nếu chọn ATM / Visa
    if (empty($payErrors) && $method === 'Thẻ ATM/Visa') {
        $cardNumber = preg_replace('/\s+/', '', trim($_POST['card_number'] ?? ''));
        $cardHolder = trim($_POST['card_holder'] ?? '');
        $cardExpiry = trim($_POST['card_expiry'] ?? '');
        $cardCvv    = trim($_POST['card_cvv'] ?? '');

        if (!preg_match('/^[0-9]{12,19}$/', $cardNumber)) {
            $payErrors[] = "Số thẻ không hợp lệ (phải gồm 12 - 19 chữ số).";
        }
        if (mb_strlen($cardHolder) < 2 || !preg_match('/^[\p{L}\s]{2,100}$/u', $cardHolder)) {
            $payErrors[] = "Tên chủ thẻ không hợp lệ (chỉ nhập chữ cái và khoảng trắng).";
        }
        if (!preg_match('/^(0[1-9]|1[0-2])\/([0-9]{2})$/', $cardExpiry, $mExp)) {
            $payErrors[] = "Ngày hết hạn thẻ phải theo định dạng MM/YY (VD: 12/28).";
        } else {
            $expMonth = (int)$mExp[1];
            $expYear  = 2000 + (int)$mExp[2];
            $curYear  = (int)date('Y');
            $curMonth = (int)date('m');
            if ($expYear < $curYear || ($expYear === $curYear && $expMonth < $curMonth)) {
                $payErrors[] = "Thẻ thanh toán đã hết hạn sử dụng.";
            }
        }
        if (!preg_match('/^[0-9]{3,6}$/', $cardCvv)) {
            $payErrors[] = "Mã CVV / OTP không hợp lệ (gồm 3 - 6 chữ số).";
        }
    }

    if (empty($payErrors)) {
        $mailSent  = false;
        $mailError = '';
        $txnCode   = '';
        $conflict  = false;

        try {
            $pdo->beginTransaction();

            $stmtLock = $pdo->prepare("SELECT id FROM rooms WHERE id = ? FOR UPDATE");
            $stmtLock->execute([$booking['room_id']]);

            $stmtFresh = $pdo->prepare("
                SELECT status, payment_status,
                       IF(created_at IS NULL, 0, TIMESTAMPDIFF(SECOND, created_at, NOW())) AS elapsed_sec
                FROM bookings WHERE id = ? FOR UPDATE
            ");
            $stmtFresh->execute([$booking_id]);
            $fresh = $stmtFresh->fetch();

            if ($fresh && ($fresh['payment_status'] ?? 'unpaid') !== 'paid' && ($fresh['status'] ?? 'pending') !== 'cancelled') {
                if ((int)$fresh['elapsed_sec'] >= 900) {
                    $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")->execute([$booking_id]);
                    $pdo->commit();
                    header("Location: payment.php?booking_id=" . $booking_id . "&expired=1");
                    exit;
                }

                $stmtConf = $pdo->prepare($sqlConflict);
                $stmtConf->execute([
                    ':room_id'    => $booking['room_id'],
                    ':current_id' => $booking_id,
                    ':new_start'  => $curStartDT,
                    ':new_end'    => $curEndDT
                ]);

                if ($stmtConf->fetch()) {
                    $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ?")->execute([$booking_id]);
                    $conflict = true;
                } else {
                    $txnCode = 'TS' . date('YmdHis') . rand(10, 99);
                    $upd = $pdo->prepare("
                        UPDATE bookings
                        SET status = 'approved', payment_status = 'paid', payment_method = ?, transaction_code = ?, paid_at = NOW()
                        WHERE id = ?
                    ");
                    $upd->execute([$method, $txnCode, $booking_id]);

                    // Tự hủy các phiếu chưa thanh toán khác bị trùng phòng & trùng khung giờ
                    $cancelOthers = $pdo->prepare("
                        UPDATE bookings
                        SET status = 'cancelled'
                        WHERE room_id = :room_id
                          AND id != :current_id
                          AND (payment_status IS NULL OR payment_status != 'paid')
                          AND (status IS NULL OR status = 'pending')
                          AND TIMESTAMP(booking_date, start_time) < :new_end
                          AND TIMESTAMP(
                                IF(end_time <= start_time, DATE_ADD(booking_date, INTERVAL 1 DAY), booking_date),
                                end_time
                              ) > :new_start
                    ");
                    $cancelOthers->execute([
                        ':room_id'    => $booking['room_id'],
                        ':current_id' => $booking_id,
                        ':new_start'  => $curStartDT,
                        ':new_end'    => $curEndDT
                    ]);
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            header("Location: payment.php?booking_id=" . $booking_id . "&err=1");
            exit;
        }

        if ($conflict) {
            header("Location: payment.php?booking_id=" . $booking_id . "&conflict=1");
            exit;
        }

        if (!empty($booking['customer_email']) && function_exists('sendBookingEmail')) {
            $mailSent = sendBookingEmail($booking['customer_email'], [
                'booking_id'       => $booking_id,
                'customer_name'    => $booking['customer_name'],
                'customer_phone'   => $booking['customer_phone'],
                'room_name'        => $booking['room_name'],
                'booking_date'     => $booking['booking_date'],
                'start_time'       => substr($booking['start_time'], 0, 5),
                'end_time'         => substr($booking['end_time'], 0, 5),
                'services_text'    => $booking['srv_list'] ?? '',
                'total_price'      => $totalPrice,
                'payment_method'   => $method,
                'transaction_code' => $txnCode
            ], $mailError);

            if (!$mailSent) {
                $_SESSION['mail_error'] = $mailError;
            } else {
                unset($_SESSION['mail_error']);
            }
        } else {
            $_SESSION['mail_error'] = 'Phiếu đặt phòng chưa có địa chỉ Email người nhận.';
        }

        header("Location: payment.php?booking_id=" . $booking_id . "&paid=1&mail=" . ($mailSent ? '1' : '0'));
        exit;
    }
}

$mailErrorDisplay = '';
if (isset($_GET['mail']) && $_GET['mail'] === '0' && !empty($_SESSION['mail_error'])) {
    $mailErrorDisplay = $_SESSION['mail_error'];
    unset($_SESSION['mail_error']);
}

if (function_exists('getVietQrUrl')) {
    $qrPayUrl = getVietQrUrl($totalPrice, $booking_id);
} else {
    $qrPayUrl = "https://img.vietqr.io/image/MB-0901337955-compact2.png?amount={$totalPrice}&addInfo=" . rawurlencode("THESONG {$booking_id}");
}

$uploadDir  = dirname(__DIR__) . '/uploads/';
$bgBeachUrl = file_exists($uploadDir . 'bg_vungtau.jpg')
    ? '../uploads/bg_vungtau.jpg?v=' . filemtime($uploadDir . 'bg_vungtau.jpg')
    : 'https://images.unsplash.com/photo-1507525428034-b723cf961d3e?auto=format&fit=crop&w=1600&q=80';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Thanh toán phiếu #<?= $booking_id ?> - The Sóng Vũng Tàu</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body {
            background-image: linear-gradient(rgba(12, 24, 46, 0.65), rgba(12, 24, 46, 0.82)),
                              url('<?= $bgBeachUrl ?>');
            background-size: cover;
            background-position: center;
            background-attachment: fixed;
            min-height: 100vh;
        }
        .method-card {
            cursor: pointer;
            border: 2px solid #dee2e6;
            border-radius: 10px;
            padding: 12px;
            transition: all 0.2s;
            background: #fff;
        }
        .method-card:hover { border-color: #0d6efd; }
        .method-card.active {
            border-color: #0d6efd;
            background: #f0f6ff;
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.2);
        }
        .momo-box {
            background: linear-gradient(135deg, #a50064, #d82d8b);
            color: #fff;
            border-radius: 10px;
            padding: 18px;
        }
        .loading-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.72);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 9999;
            color: #fff;
            flex-direction: column;
        }
        @media print {
            .no-print { display: none !important; }
            body { background: #fff !important; }
        }
    </style>
</head>
<body>

<div class="loading-overlay" id="loadingOverlay">
    <div class="spinner-border text-warning mb-3" style="width: 3rem; height: 3rem;" role="status"></div>
    <h5 class="fw-bold mb-1">Đang xử lý thanh toán...</h5>
    <p class="small text-light mb-0">Vui lòng chờ trong giây lát</p>
</div>

<nav class="navbar navbar-dark bg-dark border-bottom border-secondary mb-4 shadow no-print">
    <div class="container">
        <a class="navbar-brand fw-bold text-warning" href="book.php">THE SÓNG VŨNG TÀU - THANH TOÁN</a>
        <a href="book.php" class="btn btn-sm btn-outline-light">← Quay lại trang đặt phòng</a>
    </div>
</nav>

<div class="container pb-5">
    <div class="row justify-content-center">
        <div class="col-lg-9">

            <?php if (isset($_GET['mail']) && $_GET['mail'] === '1'): ?>
                <div class="alert alert-info py-2 small shadow-sm no-print">
                    Đã gửi biên lai thanh toán phiếu đặt <strong>#<?= $booking_id ?></strong> về Gmail:
                    <strong><?= htmlspecialchars($booking['customer_email']) ?></strong>.
                </div>
            <?php elseif ($mailErrorDisplay !== ''): ?>
                <div class="alert alert-warning py-2 small shadow-sm no-print">
                    <strong>Chưa gửi được Gmail biên lai:</strong> <?= htmlspecialchars($mailErrorDisplay) ?>
                </div>
            <?php endif; ?>

            <?php if ($isPaid && !$isCancelled): ?>
                <div class="card shadow-lg border-0 overflow-hidden">
                    <div class="bg-success text-white text-center py-4">
                        <div style="font-size: 48px; line-height: 1;">✓</div>
                        <h4 class="fw-bold mt-2 mb-1">THANH TOÁN THÀNH CÔNG</h4>
                        <p class="mb-0 small">Căn hộ của bạn đã được xác nhận đặt chỗ thành công.</p>
                    </div>
                    <div class="card-body p-4 bg-white">
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <div class="small text-muted">Mã giao dịch</div>
                                <div class="fw-bold text-primary fs-5"><?= htmlspecialchars($booking['transaction_code'] ?: ('TS' . $booking_id)) ?></div>
                            </div>
                            <div class="col-md-6 text-md-end">
                                <div class="small text-muted">Thời gian thanh toán</div>
                                <div class="fw-bold"><?= !empty($booking['paid_at']) ? date('H:i:s - d/m/Y', strtotime($booking['paid_at'])) : date('H:i:s - d/m/Y') ?></div>
                            </div>
                        </div>

                        <table class="table table-bordered small mb-4">
                            <tr>
                                <th class="bg-light w-40">Mã phiếu đặt</th>
                                <td class="fw-bold">#<?= $booking_id ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light">Khách hàng</th>
                                <td><?= htmlspecialchars($booking['customer_name']) ?> — <?= htmlspecialchars($booking['customer_phone']) ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light">Email nhận biên lai</th>
                                <td><?= htmlspecialchars($booking['customer_email'] ?: 'Chưa cung cấp') ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light">Căn hộ</th>
                                <td class="fw-bold text-primary"><?= htmlspecialchars($booking['room_name']) ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light">Ngày &amp; Khung giờ</th>
                                <td><?= date('d/m/Y', strtotime($booking['booking_date'])) ?> (<?= substr($booking['start_time'], 0, 5) ?> - <?= substr($booking['end_time'], 0, 5) ?> • <?= $hours ?> giờ)</td>
                            </tr>
                            <tr>
                                <th class="bg-light">Dịch vụ đi kèm</th>
                                <td><?= htmlspecialchars($booking['srv_list'] ?: 'Không có') ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light">Phương thức thanh toán</th>
                                <td><span class="badge bg-info text-dark"><?= htmlspecialchars($booking['payment_method'] ?: 'VietQR') ?></span></td>
                            </tr>
                            <tr>
                                <th class="bg-light">Tổng tiền đã thanh toán</th>
                                <td class="fw-bold text-success fs-5"><?= number_format($totalPrice) ?>đ</td>
                            </tr>
                        </table>

                        <div class="d-flex justify-content-center gap-2 no-print">
                            <button type="button" onclick="window.print()" class="btn btn-outline-secondary fw-semibold">In biên lai</button>
                            <a href="book.php" class="btn btn-primary fw-bold px-4">Về trang đặt phòng</a>
                        </div>
                    </div>
                </div>

            <?php else: ?>
                <div class="row g-4 align-items-start">
                    <div class="col-md-5">
                        <div class="card shadow border-0">
                            <div class="card-header bg-dark text-warning fw-bold">
                                Chi Tiết Phiếu Đặt #<?= $booking_id ?>
                            </div>
                            <div class="card-body small">
                                <div class="mb-2"><strong>Khách hàng:</strong> <?= htmlspecialchars($booking['customer_name']) ?></div>
                                <div class="mb-2"><strong>SĐT:</strong> <?= htmlspecialchars($booking['customer_phone']) ?></div>
                                <div class="mb-2"><strong>Email:</strong> <?= htmlspecialchars($booking['customer_email'] ?: 'Chưa cung cấp') ?></div>
                                <div class="mb-2"><strong>Căn hộ:</strong> <span class="text-primary fw-bold"><?= htmlspecialchars($booking['room_name']) ?></span></div>
                                <div class="mb-2"><strong>Ngày nhận:</strong> <?= date('d/m/Y', strtotime($booking['booking_date'])) ?></div>
                                <div class="mb-2"><strong>Khung giờ:</strong> <?= substr($booking['start_time'], 0, 5) ?> - <?= substr($booking['end_time'], 0, 5) ?> (<?= $hours ?> giờ)</div>
                                <div class="mb-3"><strong>Dịch vụ:</strong> <?= htmlspecialchars($booking['srv_list'] ?: 'Không có') ?></div>

                                <hr>
                                <div class="d-flex justify-content-between mb-1">
                                    <span>Tiền phòng (<?= $hours ?>h):</span>
                                    <span><?= number_format($roomCost) ?>đ</span>
                                </div>
                                <div class="d-flex justify-content-between mb-2">
                                    <span>Dịch vụ thêm:</span>
                                    <span><?= number_format($srvCost) ?>đ</span>
                                </div>
                                <div class="d-flex justify-content-between align-items-center p-2 bg-warning bg-opacity-25 rounded">
                                    <strong class="text-dark">TỔNG THANH TOÁN:</strong>
                                    <strong class="text-danger fs-5"><?= number_format($totalPrice) ?>đ</strong>
                                </div>

                                <?php if (!$isCancelled && !$isSlotTaken): ?>
                                    <div class="mt-3 text-center">
                                        <span class="badge bg-secondary" id="countdownBadge">Hết hạn phiên thanh toán sau: <span id="countdown">--:--</span></span>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <div class="col-md-7">
                        <div class="card shadow border-0">
                            <div class="card-header bg-primary text-white fw-bold">
                                Chọn Phương Thức Thanh Toán
                            </div>
                            <div class="card-body">
                                <?php if (isset($_GET['conflict']) || $isSlotTaken): ?>
                                    <div class="alert alert-danger mb-3">
                                        <strong>Không thể thanh toán!</strong> Căn hộ <strong><?= htmlspecialchars($booking['room_name']) ?></strong>
                                        trong khung giờ này vừa có khách khác thanh toán và giữ chỗ thành công.
                                    </div>
                                    <a href="book.php" class="btn btn-primary w-100 fw-bold">Quay lại chọn căn hộ / khung giờ khác</a>
                                <?php elseif (isset($_GET['expired']) || $isExpired): ?>
                                    <div class="alert alert-danger mb-3">
                                        <strong>Phiên thanh toán đã hết hạn (quá 15 phút)!</strong> Phiếu đặt phòng đã tự động hủy để giải phóng phòng.
                                    </div>
                                    <a href="book.php" class="btn btn-primary w-100 fw-bold">Đặt lại căn hộ mới</a>
                                <?php elseif ($isCancelled): ?>
                                    <div class="alert alert-danger mb-3">Phiếu đặt phòng này đã bị hủy nên không thể thanh toán.</div>
                                    <a href="book.php" class="btn btn-primary w-100 fw-bold">Quay lại trang đặt phòng</a>
                                <?php else: ?>
                                    <?php if (!empty($payErrors)): ?>
                                        <div class="alert alert-danger py-2 small" id="serverPayError"><?= implode('<br>', $payErrors) ?></div>
                                    <?php endif; ?>
                                    <div class="alert alert-danger py-2 small d-none" id="clientPayError"></div>

                                    <form method="POST" id="payForm" onsubmit="return startPayment(event)">
                                        <input type="hidden" name="booking_id" value="<?= $booking_id ?>">
                                        <input type="hidden" name="confirm_payment" value="1">
                                        <input type="hidden" name="payment_method" id="paymentMethodInput" value="<?= htmlspecialchars($selectedMethod) ?>">

                                        <div class="row g-2 mb-3 text-center small fw-bold">
                                            <div class="col-4">
                                                <div class="method-card <?= $selectedMethod === 'VietQR' ? 'active' : '' ?>" id="tabVietQR" onclick="selectMethod('VietQR')">
                                                    <div>Chuyển khoản</div>
                                                    <div class="text-primary">VietQR</div>
                                                </div>
                                            </div>
                                            <div class="col-4">
                                                <div class="method-card <?= $selectedMethod === 'Ví MoMo' ? 'active' : '' ?>" id="tabMoMo" onclick="selectMethod('Ví MoMo')">
                                                    <div>Ví điện tử</div>
                                                    <div style="color:#a50064;">MoMo</div>
                                                </div>
                                            </div>
                                            <div class="col-4">
                                                <div class="method-card <?= $selectedMethod === 'Thẻ ATM/Visa' ? 'active' : '' ?>" id="tabCard" onclick="selectMethod('Thẻ ATM/Visa')">
                                                    <div>Thẻ ngân hàng</div>
                                                    <div class="text-success">ATM / Visa</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div id="paneVietQR" class="text-center p-3 border rounded bg-light mb-3 <?= $selectedMethod !== 'VietQR' ? 'd-none' : '' ?>">
                                            <div class="fw-bold text-primary small mb-2">Quét mã VietQR bằng ứng dụng Ngân hàng</div>
                                            <img src="<?= htmlspecialchars($qrPayUrl) ?>" alt="VietQR" style="max-width: 220px;" class="img-fluid rounded border bg-white p-1 mb-2">
                                            <div class="small">
                                                <div>Ngân hàng: <strong>MB Bank</strong> • STK: <strong>0901337955</strong></div>
                                                <div>Nội dung CK: <strong class="text-danger">THESONG <?= $booking_id ?></strong></div>
                                            </div>
                                        </div>

                                        <div id="paneMoMo" class="momo-box text-center mb-3 <?= $selectedMethod !== 'Ví MoMo' ? 'd-none' : '' ?>">
                                            <div class="fw-bold fs-6 mb-1">THANH TOÁN BẰNG VÍ MOMO</div>
                                            <p class="small mb-2">Mở ứng dụng MoMo và chuyển khoản theo thông tin bên dưới:</p>
                                            <div class="bg-white text-dark rounded p-2 d-inline-block small fw-bold mb-2">
                                                SĐT MoMo: 0901.337.955 — THE SONG VUNG TAU
                                            </div>
                                            <div class="small">Số tiền: <strong><?= number_format($totalPrice) ?>đ</strong> • Lời nhắn: <strong>THESONG <?= $booking_id ?></strong></div>
                                        </div>

                                        <div id="paneCard" class="p-3 border rounded bg-light mb-3 <?= $selectedMethod !== 'Thẻ ATM/Visa' ? 'd-none' : '' ?>">
                                            <div class="fw-bold small text-success mb-2">Thông tin thẻ thanh toán</div>
                                            <div class="mb-2">
                                                <label class="form-label small fw-bold mb-1">Số thẻ</label>
                                                <input type="text" name="card_number" id="cardNumber" class="form-control form-control-sm" value="<?= htmlspecialchars($_POST['card_number'] ?? '9704 2200 1234 5678') ?>" placeholder="12 - 19 chữ số">
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label small fw-bold mb-1">Tên chủ thẻ</label>
                                                <input type="text" name="card_holder" id="cardHolder" class="form-control form-control-sm" value="<?= htmlspecialchars($_POST['card_holder'] ?? strtoupper($booking['customer_name'])) ?>" placeholder="NGUYEN VAN A">
                                            </div>
                                            <div class="row g-2">
                                                <div class="col-6">
                                                    <label class="form-label small fw-bold mb-1">Ngày hết hạn (MM/YY)</label>
                                                    <input type="text" name="card_expiry" id="cardExpiry" class="form-control form-control-sm" value="<?= htmlspecialchars($_POST['card_expiry'] ?? '12/28') ?>" placeholder="12/28">
                                                </div>
                                                <div class="col-6">
                                                    <label class="form-label small fw-bold mb-1">Mã CVV / OTP</label>
                                                    <input type="text" name="card_cvv" id="cardCvv" class="form-control form-control-sm" value="<?= htmlspecialchars($_POST['card_cvv'] ?? '888') ?>" placeholder="3 - 6 chữ số">
                                                </div>
                                            </div>
                                        </div>

                                        <button type="submit" id="btnConfirmPay" class="btn btn-success w-100 fw-bold py-2 mb-2">
                                            XÁC NHẬN THANH TOÁN <?= number_format($totalPrice) ?>đ
                                        </button>
                                        <a href="book.php" class="btn btn-outline-secondary w-100 btn-sm">Thanh toán sau (Quay lại)</a>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<script>
function selectMethod(method) {
    document.getElementById('paymentMethodInput').value = method;

    document.getElementById('tabVietQR').classList.toggle('active', method === 'VietQR');
    document.getElementById('tabMoMo').classList.toggle('active', method === 'Ví MoMo');
    document.getElementById('tabCard').classList.toggle('active', method === 'Thẻ ATM/Visa');

    document.getElementById('paneVietQR').classList.toggle('d-none', method !== 'VietQR');
    document.getElementById('paneMoMo').classList.toggle('d-none', method !== 'Ví MoMo');
    document.getElementById('paneCard').classList.toggle('d-none', method !== 'Thẻ ATM/Visa');

    const errBox = document.getElementById('clientPayError');
    if (errBox) errBox.classList.add('d-none');
}

function startPayment(e) {
    e.preventDefault();
    const method = document.getElementById('paymentMethodInput').value;
    const errBox = document.getElementById('clientPayError');
    if (errBox) {
        errBox.classList.add('d-none');
        errBox.innerHTML = '';
    }

    if (method === 'Thẻ ATM/Visa') {
        const errs   = [];
        const num    = (document.getElementById('cardNumber').value || '').replace(/\s+/g, '');
        const holder = (document.getElementById('cardHolder').value || '').trim();
        const expiry = (document.getElementById('cardExpiry').value || '').trim();
        const cvv    = (document.getElementById('cardCvv').value || '').trim();

        if (!/^[0-9]{12,19}$/.test(num)) {
            errs.push('Số thẻ không hợp lệ (phải gồm 12 - 19 chữ số).');
        }
        if (holder.length < 2 || /[0-9!@#$%^&*()_+=[\]{};':"\\|,.<>/?-]/.test(holder)) {
            errs.push('Tên chủ thẻ không hợp lệ (chỉ nhập chữ cái và khoảng trắng).');
        }
        const mExp = expiry.match(/^(0[1-9]|1[0-2])\/([0-9]{2})$/);
        if (!mExp) {
            errs.push('Ngày hết hạn thẻ phải theo định dạng MM/YY (VD: 12/28).');
        } else {
            const now      = new Date();
            const expYear  = 2000 + parseInt(mExp[2], 10);
            const expMonth = parseInt(mExp[1], 10);
            if (expYear < now.getFullYear() || (expYear === now.getFullYear() && expMonth < (now.getMonth() + 1))) {
                errs.push('Thẻ thanh toán đã hết hạn sử dụng.');
            }
        }
        if (!/^[0-9]{3,6}$/.test(cvv)) {
            errs.push('Mã CVV / OTP không hợp lệ (gồm 3 - 6 chữ số).');
        }

        if (errs.length > 0) {
            if (errBox) {
                errBox.innerHTML = errs.join('<br>');
                errBox.classList.remove('d-none');
            }
            return false;
        }
    }

    document.getElementById('loadingOverlay').style.display = 'flex';
    setTimeout(function() {
        document.getElementById('payForm').submit();
    }, 1500);
    return false;
}

// Đồng bộ đếm ngược 15 phút theo thời điểm tạo đơn trên server
const cdEl = document.getElementById('countdown');
if (cdEl) {
    let remainingSec = <?= (int)$remainingSec ?>;

    const renderTimer = function() {
        const m = String(Math.floor(remainingSec / 60)).padStart(2, '0');
        const s = String(remainingSec % 60).padStart(2, '0');
        cdEl.innerText = m + ':' + s;

        if (remainingSec <= 0) {
            const btn = document.getElementById('btnConfirmPay');
            const badge = document.getElementById('countdownBadge');
            if (btn) {
                btn.disabled = true;
                btn.innerText = 'PHIÊN THANH TOÁN ĐÃ HẾT HẠN';
            }
            if (badge) {
                badge.classList.replace('bg-secondary', 'bg-danger');
            }
        }
    };

    renderTimer();
    const timerId = setInterval(function() {
        if (remainingSec <= 0) {
            clearInterval(timerId);
            return;
        }
        remainingSec--;
        renderTimer();
    }, 1000);
}
</script>
</body>
</html>