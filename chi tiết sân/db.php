<?php
/**
 * Kết nối MySQLi dùng chung cho phân hệ chi tiết sân.
 * Tái sử dụng kết nối của trang chủ để thống nhất cấu hình database.
 */
require_once dirname(__DIR__) . '/Trang chủ banner/connect.php';

if (empty($db_connected) || !($conn instanceof mysqli)) {
    http_response_code(500);
    die(
        '<meta charset="utf-8">' .
        '<h3>Không thể kết nối cơ sở dữ liệu SportBooking</h3>' .
        '<p>Hãy bật MySQL trong XAMPP và kiểm tra database <b>he_thong_dat_san_bong</b>.</p>' .
        '<pre>' . htmlspecialchars($db_error ?? 'Lỗi kết nối MySQL.', ENT_QUOTES, 'UTF-8') . '</pre>'
    );
}
