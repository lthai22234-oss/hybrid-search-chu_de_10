<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

function getVietQrUrl($amount, $bookingId) {
    $bankId      = 'MB';
    $accountNo   = '0901337955';
    $accountName = 'THE SONG VUNG TAU';
    $addInfo     = "THESONG {$bookingId}";
    return "https://img.vietqr.io/image/{$bankId}-{$accountNo}-compact2.png?amount=" . (int)$amount
         . "&addInfo=" . rawurlencode($addInfo)
         . "&accountName=" . rawurlencode($accountName);
}

function sendBookingEmail($toEmail, $data, &$errorMsg = '') {
    $myGmail     = 'letanhaicv@gmail.com'; // <--- KIỂM TRA KỸ: đúng Gmail tạo App Password (coi chừng dư chữ n)
    $appPassword = 'adkmevemvsxxtpvq';      // <--- App Password 16 ký tự (không dấu cách)

    $servicesHtml   = !empty($data['services_text']) ? htmlspecialchars($data['services_text']) : 'Không có';
    $dateFormatted  = date('d/m/Y', strtotime($data['booking_date']));
    $totalFormatted = number_format($data['total_price']) . 'đ';
    $txnCode        = htmlspecialchars($data['transaction_code'] ?? ('TS' . $data['booking_id']));
    $payMethod      = htmlspecialchars($data['payment_method'] ?? 'VietQR');

    $htmlBody = "
    <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; border: 1px solid #ddd; border-radius: 8px; overflow: hidden;'>
        <div style='background-color: #198754; color: #ffffff; padding: 20px; text-align: center;'>
            <h2 style='margin: 0;'>BIÊN LAI THANH TOÁN THÀNH CÔNG</h2>
            <p style='margin: 5px 0 0; font-size: 14px;'>The Sóng Apartment - 28 Thi Sách, TP. Vũng Tàu</p>
        </div>
        <div style='padding: 20px; color: #333; line-height: 1.6;'>
            <p>Xin chào <strong>" . htmlspecialchars($data['customer_name']) . "</strong>,</p>
            <p>Thanh toán của bạn đã được xác nhận và căn hộ đã được giữ chỗ thành công. Dưới đây là thông tin biên lai nhận phòng:</p>
            <table style='width: 100%; border-collapse: collapse; margin: 15px 0;'>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa; width: 42%;'><strong>Mã phiếu đặt:</strong></td><td style='padding: 8px; border: 1px solid #eee; color: #0d6efd; font-weight: bold;'>#{$data['booking_id']}</td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Mã giao dịch:</strong></td><td style='padding: 8px; border: 1px solid #eee; font-weight: bold;'>{$txnCode}</td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Khách hàng:</strong></td><td style='padding: 8px; border: 1px solid #eee;'>" . htmlspecialchars($data['customer_name']) . " ({$data['customer_phone']})</td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Căn hộ:</strong></td><td style='padding: 8px; border: 1px solid #eee;'><strong>" . htmlspecialchars($data['room_name']) . "</strong></td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Ngày nhận phòng:</strong></td><td style='padding: 8px; border: 1px solid #eee;'><strong>{$dateFormatted}</strong></td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Check-in / Check-out:</strong></td><td style='padding: 8px; border: 1px solid #eee;'><strong>{$data['start_time']} - {$data['end_time']}</strong></td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Dịch vụ đi kèm:</strong></td><td style='padding: 8px; border: 1px solid #eee;'>{$servicesHtml}</td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Phương thức thanh toán:</strong></td><td style='padding: 8px; border: 1px solid #eee;'>{$payMethod}</td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Trạng thái:</strong></td><td style='padding: 8px; border: 1px solid #eee; color: #198754; font-weight: bold;'>Đã thanh toán &amp; Đã xác nhận</td></tr>
                <tr><td style='padding: 8px; border: 1px solid #eee; background: #f8f9fa;'><strong>Tổng tiền đã thanh toán:</strong></td><td style='padding: 8px; border: 1px solid #eee; color: #dc3545; font-size: 16px; font-weight: bold;'>{$totalFormatted}</td></tr>
            </table>
            <p style='font-size: 13px; color: #666; margin-bottom: 0;'>Vui lòng xuất trình mã phiếu <strong>#{$data['booking_id']}</strong> hoặc mã giao dịch <strong>{$txnCode}</strong> tại quầy lễ tân khi nhận phòng. Hotline hỗ trợ: 0901.337.955.</p>
        </div>
    </div>";

    // Tự động thử cả cổng 587 (TLS) và 465 (SSL)
    $configs = [
        ['secure' => PHPMailer::ENCRYPTION_STARTTLS, 'port' => 587],
        ['secure' => PHPMailer::ENCRYPTION_SMTPS,    'port' => 465],
    ];

    foreach ($configs as $cfg) {
        $mail = new PHPMailer(true);
        try {
            $mail->isSMTP();
            $mail->Host       = 'smtp.gmail.com';
            $mail->SMTPAuth   = true;
            $mail->Username   = $myGmail;
            $mail->Password   = $appPassword;
            $mail->SMTPSecure = $cfg['secure'];
            $mail->Port       = $cfg['port'];
            $mail->CharSet    = 'UTF-8';
            $mail->Timeout    = 12;
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true
                ]
            ];

            $mail->setFrom($myGmail, 'The Sóng Apartment Vũng Tàu');
            $mail->addAddress($toEmail, $data['customer_name']);

            $mail->isHTML(true);
            $mail->Subject = "Biên lai thanh toán & Xác nhận phòng #{$data['booking_id']} - The Sóng Vũng Tàu";
            $mail->Body    = $htmlBody;

            $mail->send();
            $errorMsg = '';
            return true;
        } catch (Exception $e) {
            $errorMsg = $mail->ErrorInfo ?: $e->getMessage();
        }
    }

    return false;
}