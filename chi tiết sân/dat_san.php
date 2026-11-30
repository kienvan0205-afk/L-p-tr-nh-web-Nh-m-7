<?php
date_default_timezone_set('Asia/Ho_Chi_Minh');
session_start();
require_once __DIR__ . '/db.php';
// Giỏ hàng của phân hệ chi tiết sân dùng chung bảng gio_hang với trang cart.php.
$sessionId = session_id();
$cartCount = 0;
$cartCountStmt = mysqli_prepare($conn, 'SELECT COUNT(*) AS total FROM gio_hang WHERE ma_phien = ?');
if ($cartCountStmt) {
    mysqli_stmt_bind_param($cartCountStmt, 's', $sessionId);
    mysqli_stmt_execute($cartCountStmt);
    $cartCountRow = mysqli_fetch_assoc(mysqli_stmt_get_result($cartCountStmt));
    $cartCount = (int)($cartCountRow['total'] ?? 0);
    mysqli_stmt_close($cartCountStmt);
}
function h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| CHUẨN HÓA ĐƯỜNG DẪN HÌNH ẢNH SÂN TỪ MYSQL
|--------------------------------------------------------------------------
| Database có thể lưu:
| - san1.jpg
| - images/san1.jpg
| - uploads/san1.jpg
| - đường dẫn đầy đủ của thư mục dat-san
*/
function court_image_url($imagePath) {
    $imagePath = trim((string)$imagePath);

    if ($imagePath === '') {
        return '../Trang chủ banner/images/san1.jpg';
    }
    if (preg_match('~^https?://~i', $imagePath)) {
        return $imagePath;
    }

    $path = str_replace('\\', '/', $imagePath);
    $base = basename($path);

    // Ảnh tải lên từ trang quản lý chủ sân được lưu tại admin/uploads/san/.
    if (preg_match('/^[a-f0-9]{24}\\.(jpg|png|webp)$/i', $base)) {
        return '../admin/uploads/san/' . rawurlencode($base);
    }
    if (preg_match('~(?:^|/)uploads/san/([^/]+)$~i', $path, $m)) {
        return '../admin/uploads/san/' . rawurlencode(basename($m[1]));
    }

    // Tương thích với ảnh mẫu đã có trong Trang chủ banner/images/.
    if (preg_match('~^images/[a-zA-Z0-9_.-]+$~', $path)) {
        return '../Trang chủ banner/' . $path;
    }
    if (strpos($path, '/') === false && preg_match('/^[a-zA-Z0-9_.-]+\\.(jpg|jpeg|png|webp)$/i', $base)) {
        return '../Trang chủ banner/images/' . rawurlencode($base);
    }

    return '../Trang chủ banner/images/san1.jpg';
}
function flash($message, $type = 'success') {
    $_SESSION['flash'] = [
        'message' => $message,
        'type' => $type
    ];
}
function redirect_self($courtId = 0) {
    $url = 'dat_san.php';
    if ((int)$courtId > 0) {
        $url .= '?ma_san=' . (int)$courtId;
    }
    header('Location: ' . $url);
    exit;
}
function time_to_minutes($time) {
    $parts = explode(':', $time);
    return ((int)$parts[0] * 60) + (int)$parts[1];
}
/*
|--------------------------------------------------------------------------
| TÍNH GIÁ THEO KHUNG GIỜ MYSQL
|--------------------------------------------------------------------------
*/
function calculate_price($conn, $courtId, $start, $end) {
    $sql = "SELECT gio_bat_dau, gio_ket_thuc, gia_moi_gio
            FROM khung_gio
            WHERE ma_san = ?
              AND gio_bat_dau IS NOT NULL
              AND gio_ket_thuc IS NOT NULL
            ORDER BY gio_bat_dau";
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        throw new Exception('Không thể truy vấn bảng giá.');
    }
    mysqli_stmt_bind_param($stmt, 'i', $courtId);
    mysqli_stmt_execute($stmt);
    $result = mysqli_stmt_get_result($stmt);
    $bands = [];
    while ($row = mysqli_fetch_assoc($result)) {
        $bands[] = $row;
    }
    mysqli_stmt_close($stmt);
    if (empty($bands)) {
        throw new Exception('Sân chưa có bảng giá ngày thường trong cơ sở dữ liệu.');
    }
    $cursor = time_to_minutes($start);
    $finish = time_to_minutes($end);
    $total = 0;
    while ($cursor < $finish) {
        $matched = false;
        foreach ($bands as $band) {
            $bandStart = time_to_minutes($band['gio_bat_dau']);
            $bandEnd = time_to_minutes($band['gio_ket_thuc']);
            if ($cursor >= $bandStart && $cursor < $bandEnd) {
                $segmentEnd = min($finish, $bandEnd);
                $hours = ($segmentEnd - $cursor) / 60;
                $total += $hours * (float)$band['gia_moi_gio'];
                $cursor = $segmentEnd;
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            throw new Exception('Khung giờ bạn chọn chưa có bảng giá trong cơ sở dữ liệu.');
        }
    }
    return $total;
}
/*
|--------------------------------------------------------------------------
| KIỂM TRA TRÙNG LỊCH ĐẶT SÂN
|--------------------------------------------------------------------------
*/
function booking_conflict($conn, $courtId, $date, $start, $end) {
    $sql = "SELECT COUNT(*) AS total
            FROM chitietdondatsan ct
            INNER JOIN dondatsan d ON d.idDon = ct.idDon
            WHERE ct.ma_san = ?
              AND ct.NgaySuDung = ?
              AND ct.GioBatDau < ?
              AND ct.GioKetThuc > ?
              AND d.TrangThai <> 3";
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        throw new Exception('Không thể kiểm tra lịch đặt sân.');
    }
    mysqli_stmt_bind_param(
        $stmt,
        'isss',
        $courtId,
        $date,
        $end,
        $start
    );
    mysqli_stmt_execute($stmt);
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
    mysqli_stmt_close($stmt);
    return (int)$row['total'] > 0;
}
/*
|--------------------------------------------------------------------------
| KIỂM TRA TRÙNG KHUNG GIỜ TRONG GIỎ HÀNG
|--------------------------------------------------------------------------
*/
function cart_conflict($cart, $courtId, $date, $start, $end) {
    foreach ($cart as $item) {
        if (
            (int)$item['ma_san'] === (int)$courtId
            && $item['ngay'] === $date
            && $start < $item['gio_ket_thuc']
            && $end > $item['gio_bat_dau']
        ) {
            return true;
        }
    }
    return false;
}
/*
|--------------------------------------------------------------------------
| LẤY THÔNG BÁO
|--------------------------------------------------------------------------
*/
$notice = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
/*
|--------------------------------------------------------------------------
| LẤY DANH SÁCH SÂN TỪ MYSQL
|--------------------------------------------------------------------------
*/
$courts = [];
$courtResult = mysqli_query(
    $conn,
    "SELECT s.ma_san, s.ma_chu_san, s.loai_san, s.ten_san,
            s.kieu_san, s.mo_ta, s.gia, s.hinh_anh, cs.dia_chi
     FROM san AS s
     LEFT JOIN chu_san AS cs ON cs.ma_chu_san = s.ma_chu_san
     WHERE s.trang_thai = 'Hoạt động'
     ORDER BY s.ma_san"
);
if ($courtResult) {
    while ($row = mysqli_fetch_assoc($courtResult)) {
        // Tạo đường dẫn dùng chung cho PHP và JavaScript.
        $row['hinh_anh_url'] = court_image_url($row['hinh_anh'] ?? '');
        $courts[] = $row;
    }
}
/*
|--------------------------------------------------------------------------
| LẤY BẢNG GIÁ TỪ MYSQL
|--------------------------------------------------------------------------
*/
$priceData = [];
$priceResult = mysqli_query(
    $conn,
    "SELECT ma_khung_gio, ma_san, gio_bat_dau, gio_ket_thuc, gia_moi_gio, trang_thai
     FROM khung_gio
     WHERE gio_bat_dau IS NOT NULL
       AND gio_ket_thuc IS NOT NULL
     ORDER BY ma_san, gio_bat_dau"
);
if ($priceResult) {
    while ($row = mysqli_fetch_assoc($priceResult)) {
        $courtId = (string)$row['ma_san'];
        if (!isset($priceData[$courtId])) {
            $priceData[$courtId] = [];
        }
        $priceData[$courtId][] = [
            'slot_id' => (int)$row['ma_khung_gio'],
            'start' => substr($row['gio_bat_dau'], 0, 5),
            'end' => substr($row['gio_ket_thuc'], 0, 5),
            'price' => (float)$row['gia_moi_gio'],
            'status' => (string)$row['trang_thai']
        ];
    }
}
/*
|--------------------------------------------------------------------------
| LẤY DỮ LIỆU ĐẶT SÂN
|--------------------------------------------------------------------------
*/
$selectedCourt = isset($_POST['ma_san'])
    ? (int)$_POST['ma_san']
    : (int)($_GET['ma_san'] ?? 0);
// Không hiển thị bộ chọn sân trên giao diện: dùng mã sân từ trang trước.
// Nếu mở trực tiếp dat_san.php để chạy thử, tự lấy sân đang hoạt động đầu tiên.
if ($selectedCourt <= 0 && !empty($courts)) {
    $selectedCourt = (int)$courts[0]['ma_san'];
}
$validSelectedCourt = false;
foreach ($courts as $courtItem) {
    if ((int)$courtItem['ma_san'] === $selectedCourt) {
        $validSelectedCourt = true;
        break;
    }
}
if (!$validSelectedCourt && !empty($courts)) {
    $selectedCourt = (int)$courts[0]['ma_san'];
}
$date = $_POST['ngay'] ?? $_GET['ngay'] ?? date('Y-m-d');
$start = $_POST['gioBatDau'] ?? '';
$end = $_POST['gioKetThuc'] ?? '';
$action = $_POST['action'] ?? '';
$isAjaxRequest = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
/*
|--------------------------------------------------------------------------
| XỬ LÝ THÊM VÀO GIỎ HÀNG
|--------------------------------------------------------------------------
*/
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // GỬI ĐÁNH GIÁ CỦA KHÁCH HÀNG
        if ($action === 'review') {
            $selectedCourt = (int)($_POST['ma_san'] ?? $selectedCourt);
            $courtExistsForReview = false;
            foreach ($courts as $courtItem) {
                if ((int)$courtItem['ma_san'] === $selectedCourt) {
                    $courtExistsForReview = true;
                    break;
                }
            }
            if (!$courtExistsForReview) {
                throw new Exception('Không xác định được sân cần đánh giá.');
            }
            $tenDanhGia = trim($_POST['ten_danh_gia'] ?? '');
            $soSao = (int)($_POST['so_sao'] ?? 0);
            $noiDungDanhGia = trim($_POST['noi_dung_danh_gia'] ?? '');

            if ($tenDanhGia === '' || mb_strlen($tenDanhGia) > 60) {
                throw new Exception('Vui lòng nhập biệt danh (tối đa 60 ký tự).');
            }
            if ($soSao < 1 || $soSao > 5) {
                throw new Exception('Vui lòng chọn số sao từ 1 đến 5.');
            }
            if ($noiDungDanhGia === '' || mb_strlen($noiDungDanhGia) > 1000) {
                throw new Exception('Vui lòng nhập nội dung đánh giá (tối đa 1.000 ký tự).');
            }

            $sqlReview = "INSERT INTO danh_gia_san
                          (ma_san, ten_nguoi_danh_gia, so_sao, noi_dung, ngay_danh_gia)
                          VALUES (?, ?, ?, ?, NOW())";
            $stmtReview = mysqli_prepare($conn, $sqlReview);
            if (!$stmtReview) {
                throw new Exception('Không thể chuẩn bị lưu đánh giá. Hãy kiểm tra bảng danh_gia_san.');
            }
            mysqli_stmt_bind_param($stmtReview, 'isis', $selectedCourt, $tenDanhGia, $soSao, $noiDungDanhGia);
            if (!mysqli_stmt_execute($stmtReview)) {
                mysqli_stmt_close($stmtReview);
                throw new Exception('Không thể lưu đánh giá vào cơ sở dữ liệu.');
            }
            mysqli_stmt_close($stmtReview);
            flash('Cảm ơn bạn đã gửi đánh giá!');
            redirect_self($selectedCourt);
        }

        if ($action === 'add' || $action === 'quick_checkout') {
            // BẮT BUỘC đăng nhập tài khoản khách hàng trước mọi thao tác đặt sân.
            // Kiểm tra ở phía máy chủ để không thể vượt qua bằng cách tự gửi POST/AJAX.
            $isCustomer = ($_SESSION['vai_tro'] ?? '') === 'Khách hàng'
                && (int)($_SESSION['idKH'] ?? 0) > 0;

            if (!$isCustomer) {
                $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '/chi tiết sân/dat_san.php';
                $returnPath = $scriptPath
                    . '?ma_san=' . $selectedCourt
                    . '&ngay=' . rawurlencode($date);
                $loginUrl = '../Đăng nhập/dangnhap.php?notice=book&return=' . rawurlencode($returnPath);

                if ($isAjaxRequest) {
                    http_response_code(401);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'success' => false,
                        'message' => 'Bạn cần đăng nhập tài khoản khách hàng để đặt sân.',
                        'redirect' => $loginUrl
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }

                header('Location: ' . $loginUrl);
                exit;
            }

            $slotId = (int)($_POST['ma_khung_gio'] ?? 0);
            $dateObj = DateTime::createFromFormat('Y-m-d', $date);
            if (!$dateObj || $dateObj->format('Y-m-d') !== $date || $date < date('Y-m-d')) {
                throw new Exception('Ngày đặt không hợp lệ hoặc đã qua.');
            }

            $slotStmt = mysqli_prepare(
                $conn,
                'SELECT ma_khung_gio, ma_san, gio_bat_dau, gio_ket_thuc, gia_moi_gio, trang_thai
                 FROM khung_gio WHERE ma_khung_gio = ? AND ma_san = ? LIMIT 1'
            );
            if (!$slotStmt) {
                throw new Exception('Không thể đọc khung giờ từ cơ sở dữ liệu.');
            }
            mysqli_stmt_bind_param($slotStmt, 'ii', $slotId, $selectedCourt);
            mysqli_stmt_execute($slotStmt);
            $slot = mysqli_fetch_assoc(mysqli_stmt_get_result($slotStmt));
            mysqli_stmt_close($slotStmt);

            if (!$slot) {
                throw new Exception('Khung giờ không tồn tại hoặc không thuộc sân đang chọn.');
            }
            if ((string)$slot['trang_thai'] !== 'Trống') {
                throw new Exception('Khung giờ này hiện không nhận đặt. Vui lòng chọn khung khác.');
            }

            $slotStart = substr($slot['gio_bat_dau'], 0, 5);
            $slotEnd = substr($slot['gio_ket_thuc'], 0, 5);
            if ($start !== $slotStart || $end !== $slotEnd) {
                throw new Exception('Vui lòng chọn đúng một khung giờ có trong bảng giá.');
            }

            if ($date === date('Y-m-d')) {
                $currentMinutes = ((int)date('H') * 60) + (int)date('i');
                if (time_to_minutes($slotStart) <= $currentMinutes) {
                    throw new Exception('Giờ bắt đầu phải muộn hơn thời điểm hiện tại.');
                }
            }

            // Kiểm tra các đơn đã đặt có khung giờ chồng lấn với khung đang chọn hay không.
            $conflictStmt = mysqli_prepare(
                $conn,
                "SELECT COUNT(*) AS total
                 FROM chitietdondatsan ct
                 INNER JOIN dondatsan d ON d.idDon = ct.idDon
                 INNER JOIN khung_gio booked ON booked.ma_khung_gio = ct.ma_khung_gio
                 WHERE booked.ma_san = ?
                   AND ct.ngay_choi = ?
                   AND d.TrangThai <> 3
                   AND booked.gio_bat_dau < ?
                   AND booked.gio_ket_thuc > ?"
            );
            if (!$conflictStmt) {
                throw new Exception('Không thể kiểm tra lịch sân đã đặt.');
            }
            mysqli_stmt_bind_param($conflictStmt, 'isss', $selectedCourt, $date, $slotEnd, $slotStart);
            mysqli_stmt_execute($conflictStmt);
            $conflictRow = mysqli_fetch_assoc(mysqli_stmt_get_result($conflictStmt));
            mysqli_stmt_close($conflictStmt);
            if ((int)($conflictRow['total'] ?? 0) > 0) {
                throw new Exception('Khung giờ này đã có khách đặt. Vui lòng chọn khung khác.');
            }

            // Không cho thêm trùng cùng khung giờ/ngày trong giỏ hàng của phiên hiện tại.
            $duplicateStmt = mysqli_prepare(
                $conn,
                'SELECT COUNT(*) AS total FROM gio_hang WHERE ma_phien = ? AND ma_khung_gio = ? AND ngay_choi = ?'
            );
            if (!$duplicateStmt) {
                throw new Exception('Không thể kiểm tra giỏ hàng.');
            }
            mysqli_stmt_bind_param($duplicateStmt, 'sis', $sessionId, $slotId, $date);
            mysqli_stmt_execute($duplicateStmt);
            $duplicateRow = mysqli_fetch_assoc(mysqli_stmt_get_result($duplicateStmt));
            mysqli_stmt_close($duplicateStmt);
            if ((int)($duplicateRow['total'] ?? 0) > 0) {
                throw new Exception('Khung giờ này đã có trong giỏ hàng của bạn.');
            }

            // Ghi vào cùng bảng gio_hang mà cart.php và xacnhan.php đang sử dụng.
            $insertStmt = mysqli_prepare(
                $conn,
                'INSERT INTO gio_hang (ma_phien, ma_san, ma_khung_gio, ngay_choi) VALUES (?, ?, ?, ?)'
            );
            if (!$insertStmt) {
                throw new Exception('Không thể chuẩn bị thêm sân vào giỏ hàng.');
            }
            mysqli_stmt_bind_param($insertStmt, 'siis', $sessionId, $selectedCourt, $slotId, $date);
            if (!mysqli_stmt_execute($insertStmt)) {
                $insertError = mysqli_stmt_error($insertStmt);
                mysqli_stmt_close($insertStmt);
                throw new Exception('Không thể thêm sân vào giỏ hàng: ' . $insertError);
            }
            $newCartId = (int)mysqli_insert_id($conn);
            mysqli_stmt_close($insertStmt);
            $cartCount++;

            if ($action === 'quick_checkout') {
                // Mở thẳng bước xác nhận đơn với đúng dòng giỏ hàng vừa tạo.
                echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><title>Đang chuyển đến thanh toán</title></head><body>';
                echo '<form id="quickCheckoutForm" method="post" action="../giỏ hàng, thanh toán/xacnhan.php">';
                echo '<input type="hidden" name="ids[]" value="' . $newCartId . '">';
                echo '</form><script>document.getElementById("quickCheckoutForm").submit();</script>';
                echo '</body></html>';
                exit;
            }

            // Thêm vào giỏ hàng bằng AJAX: không tải lại trang, trả số lượng mới cho biểu tượng giỏ hàng.
            if ($action === 'add') {
                if ($isAjaxRequest) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode([
                        'success' => true,
                        'message' => 'Đã thêm sân vào giỏ hàng.',
                        'cartCount' => $cartCount
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                flash('Đã thêm sân vào giỏ hàng.', 'success');
                redirect_self($selectedCourt);
            }

            // Thanh toán nhanh chưa đăng nhập: yêu cầu đăng nhập qua trang giỏ hàng như luồng hiện tại.
            $_SESSION['flash'] = [
                'msg' => 'Sân đã được thêm vào giỏ hàng. Vui lòng đăng nhập để tiếp tục thanh toán.',
                'type' => 'ok'
            ];
            header('Location: ../giỏ hàng, thanh toán/cart.php');
            exit;
        }
    } catch (Throwable $e) {
        if ($isAjaxRequest && $action === 'add') {
            http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => $e->getMessage()
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $notice = [
            'message' => $e->getMessage(),
            'type' => 'error'
        ];
    }
}
/*
|--------------------------------------------------------------------------
| LẤY THÔNG TIN SÂN ĐANG CHỌN
|--------------------------------------------------------------------------
*/
$selectedName = 'Chưa chọn';
$selectedCourtData = null;
foreach ($courts as $court) {
    if ((int)$court['ma_san'] === $selectedCourt) {
        $selectedCourtData = $court;
        $selectedName = (!empty($court['ten_san']) ? $court['ten_san'] : $court['loai_san'])
            . ' - '
            . $court['kieu_san']
            . ' (#'
            . $court['ma_san']
            . ')';
        break;
    }
}

/*
|--------------------------------------------------------------------------
| LẤY DANH SÁCH ĐÁNH GIÁ TỪ MYSQL
|--------------------------------------------------------------------------
*/
$reviews = [];
$reviewCount = 0;
$averageRating = 0;
$reviewResult = mysqli_query(
    $conn,
    "SELECT ten_nguoi_danh_gia, so_sao, noi_dung, ngay_danh_gia
     FROM danh_gia_san
     WHERE ma_san = " . (int)$selectedCourt . "
     ORDER BY ngay_danh_gia DESC"
);
if ($reviewResult) {
    while ($reviewRow = mysqli_fetch_assoc($reviewResult)) {
        $reviews[] = $reviewRow;
    }
    $reviewCount = count($reviews);
    if ($reviewCount > 0) {
        $sumStars = 0;
        foreach ($reviews as $reviewRow) {
            $sumStars += (int)$reviewRow['so_sao'];
        }
        $averageRating = round($sumStars / $reviewCount, 1);
    }
}

?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đặt sân thể thao VAA</title>
    <link rel="stylesheet" href="style_dat_san1.css?v=20261130-auth-booking">
</head>
<body>
<header>
    <nav>
        <div class="menu">
            <a href="../Trang chủ banner/index.php">Trang chủ</a>
        </div>
        <a href="../giỏ hàng, thanh toán/cart.php" class="gio-hang-menu" id="gioHang" aria-label="Mở giỏ hàng">
            🛒 Giỏ hàng <span id="cartCount"><?php echo (int)$cartCount; ?></span>
        </a>
    </nav>
</header>
<!-- THÔNG TIN SÂN ĐƯỢC CHỌN -->
<div class="khung">
    <div class="hinh-san">
        <img
            id="hinhAnhSan"
            src="<?php
                echo h($selectedCourtData['hinh_anh_url'] ?? '../Trang chủ banner/images/san1.jpg');
            ?>"
            alt="Hình ảnh sân thể thao"
        >
    </div>
    <div class="gioi-thieu-san">
        <h2 id="tenSanGioiThieu">
            <?php
                echo $selectedCourtData
                    ? h(!empty($selectedCourtData['ten_san']) ? $selectedCourtData['ten_san'] : $selectedCourtData['loai_san'])
                    : 'Sân thể thao VAA';
            ?>
        </h2>
        <p>
            <b>Kiểu sân:</b>
            <span id="kieuSanGioiThieu">
                <?php
                    echo $selectedCourtData
                        ? h($selectedCourtData['kieu_san'])
                        : 'Chưa chọn sân';
                ?>
            </span>
        </p>
        <p>
            <b>Mã sân:</b>
            <span id="maSanGioiThieu">
                <?php
                    echo $selectedCourtData
                        ? '#' . (int)$selectedCourtData['ma_san']
                        : 'Chưa chọn';
                ?>
            </span>
        </p>
        <p>
            <b>Địa chỉ:</b>
            <span id="diaChiSanGioiThieu">
                <?php echo $selectedCourtData && !empty($selectedCourtData['dia_chi'])
                    ? h($selectedCourtData['dia_chi'])
                    : 'Chưa cập nhật địa chỉ.'; ?>
            </span>
        </p>
        <p>
            <b>Đánh giá:</b>
            <span id="diemDanhGia">
                <?php if ($reviewCount > 0): ?>
                    <span style="color:#e6a000;">★</span>
                    <?php echo number_format($averageRating, 1); ?>/5
                    (<?php echo $reviewCount; ?> đánh giá)
                <?php else: ?>
                    Chưa có đánh giá
                <?php endif; ?>
            </span><br>
            <b>Mô tả:</b>
            <span id="moTaSanGioiThieu">
                <?php
                    echo $selectedCourtData && !empty($selectedCourtData['mo_ta'])
                        ? h($selectedCourtData['mo_ta'])
                        : 'Thông tin sân đang được cập nhật.';
                ?>
            </span>
        </p>
    </div>
</div>
<div style="clear:both"></div>
<?php if ($notice): ?>
    <p
        class="thong-bao"
        role="status"
        style="<?php echo $notice['type'] === 'error'
            ? 'background:#ffe8e8;color:#a40000;'
            : ''; ?>"
    >
        <?php echo h($notice['message']); ?>
    </p>
<?php endif; ?>
<?php if (empty($courts)): ?>
    <p class="thong-bao" style="background:#fff0f0;color:#a40000;">
        Hiện chưa có sân nào đang hoạt động. Hãy kiểm tra dữ liệu bảng san trong MySQL.
    </p>
<?php endif; ?>
<div class="dat-san">
    <!-- Danh sách sân được giữ ẩn để JavaScript và chức năng đặt sân nhận ma_san từ URL -->
    <select id="ma_san" aria-hidden="true" tabindex="-1"
            style="position:absolute;left:-9999px;width:1px;height:1px;">
        <option value="">-- Chưa chọn sân --</option>
        <?php foreach ($courts as $court): ?>
            <option value="<?php echo (int)$court['ma_san']; ?>"
                <?php echo $selectedCourt === (int)$court['ma_san'] ? 'selected' : ''; ?>>
                <?php echo h($court['loai_san'] . ' (#' . $court['ma_san'] . ')'); ?>
            </option>
        <?php endforeach; ?>
    </select>

    <div class="lich-co-san">
        <h3>Chọn ngày</h3>
        <label for="ngay">Ngày sử dụng</label>
        <input
            type="date"
            id="ngay"
            value="<?php echo h($date); ?>"
            min="<?php echo date('Y-m-d'); ?>"
            form="formDatSan"
            name="ngay"
            required
        >
        <p>Chỉ nhận ngày hiện tại hoặc ngày trong tương lai.</p>
    </div>

    <div class="chon-gio">
        <h3>Chọn giờ</h3>
        <label for="gioBatDau">Giờ bắt đầu</label>
        <select id="gioBatDau" name="gioBatDau" form="formDatSan" required>
            <option value="">-- Chọn khung giờ có sẵn --</option>
        </select>

        <label for="gioKetThuc">Giờ kết thúc</label>
        <select id="gioKetThuc" name="gioKetThuc" form="formDatSan" required>
            <option value="">-- Chọn giờ kết thúc --</option>
        </select>
    </div>

    <div class="bang-gia">
        <h3>Bảng giá</h3>
        <div id="noiDungBangGia">
            <p>Bảng giá của sân đang xem sẽ hiển thị tại đây.</p>
        </div>
    </div>
</div>
<!-- THANH TỔNG KẾT -->
<div class="tong-ket">
    <form method="post" id="formDatSan">
        <input type="hidden" name="action" id="actionDatSan" value="add">
        <input type="hidden" name="ma_khung_gio" id="maKhungGioHidden" value="">
        <input
            type="hidden"
            name="ma_san"
            id="maSanHidden"
            value="<?php echo $selectedCourt; ?>"
        >
        <div class="thong-tin-tong">
            <span>Sân đã chọn</span>
            <strong id="hienThiSan">
                <?php echo h($selectedName); ?>
            </strong>
        </div>
        <div class="thong-tin-tong">
            <span>Ngày sử dụng</span>
            <strong id="hienThiNgay">
                <?php echo h($date ?: 'Chưa chọn'); ?>
            </strong>
        </div>
        <div class="thong-tin-tong">
            <span>Khung giờ</span>
            <strong id="hienThiGio">
                <?php
                echo h($start ?: '--:--')
                    . ' – '
                    . h($end ?: '--:--');
                ?>
            </strong>
        </div>
        <div class="thong-tin-tong">
            <span>Số giờ thuê</span>
            <strong id="hienThiSoGio">0 giờ</strong>
        </div>
        <div class="thong-tin-tong">
            <span>Thành tiền</span>
            <strong id="hienThiThanhTien">0đ</strong>
        </div>
        <div class="nut-thanh-toan">
            <button type="submit" class="nut-chon" id="btnThemGio" disabled>
                Thêm vào giỏ hàng
            </button>
            <button
                type="submit"
                class="nut-thanh-toan-nhanh"
                id="btnThanhToanNhanh"
                disabled
                title="Thêm khung giờ này vào giỏ hàng và chuyển đến bước xác nhận đơn"
            >
                Thanh toán nhanh
            </button>
        </div>
        <p id="thongBaoGia" style="color:#a40000;margin-top:10px;"></p>
    </form>
</div>
<!-- KHU VỰC ĐÁNH GIÁ KHÁCH HÀNG -->
<section class="khu-vuc-danh-gia" id="khuVucDanhGia">
    <div class="tieu-de-danh-gia">
        <h2>✎ Viết đánh giá của bạn</h2>
    </div>

    <form method="post" class="form-danh-gia" id="formDanhGia">
        <input type="hidden" name="action" value="review">
        <input type="hidden" name="ma_san" value="<?php echo (int)$selectedCourt; ?>">

        <div class="truong-danh-gia">
            <label for="ten_danh_gia">Tên của bạn</label>
            <input
                type="text"
                id="ten_danh_gia"
                name="ten_danh_gia"
                maxlength="60"
                placeholder="Nhập biệt danh của bạn"
                required
            >
        </div>

        <div class="truong-danh-gia chon-sao">
            <label>Chọn số sao</label>
            <div class="chon-sao-danh-gia" role="radiogroup" aria-label="Chọn số sao">
                <?php for ($star = 1; $star <= 5; $star++): ?>
                    <input type="radio" id="sao<?php echo $star; ?>"
                           name="so_sao" value="<?php echo $star; ?>" required>
                    <label for="sao<?php echo $star; ?>" title="<?php echo $star; ?> sao">★</label>
                <?php endfor; ?>
            </div>
        </div>

        <div class="truong-danh-gia noi-dung-danh-gia">
            <label for="noi_dung_danh_gia">Nội dung đánh giá</label>
            <textarea
                id="noi_dung_danh_gia"
                name="noi_dung_danh_gia"
                maxlength="1000"
                rows="2"
                placeholder="Viết bình luận của bạn..."
                required
            ></textarea>
        </div>

        <button type="submit" class="nut-gui-danh-gia">➤ Gửi đánh giá</button>
    </form>

    <div class="khu-vuc-xem-danh-gia">
        <button type="button" class="nut-xem-danh-gia"
                id="nutXemDanhGia" aria-expanded="false"
                aria-controls="danhSachDanhGia">
            <span id="bieuTuongXemDanhGia">⌄</span>
            Xem tất cả đánh giá (<?php echo $reviewCount; ?>)
        </button>

        <div class="danh-sach-danh-gia" id="danhSachDanhGia" hidden>
            <h3>★ Danh sách đánh giá</h3>

            <?php if ($reviewCount === 0): ?>
                <p class="chua-co-danh-gia">Chưa có đánh giá nào. Hãy là người đầu tiên đánh giá sân!</p>
            <?php else: ?>
                <?php foreach ($reviews as $review): ?>
                    <article class="mot-danh-gia">
                        <div class="avatar-danh-gia">●</div>
                        <div class="thong-tin-nguoi-danh-gia">
                            <strong><?php echo h($review['ten_nguoi_danh_gia']); ?></strong>
                            <span><?php echo date('d/m/Y', strtotime($review['ngay_danh_gia'])); ?></span>
                        </div>
                        <div class="so-sao-hien-thi" aria-label="<?php echo (int)$review['so_sao']; ?> trên 5 sao">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <span class="<?php echo $i <= (int)$review['so_sao'] ? 'sao-day' : 'sao-rong'; ?>">
                                    <?php echo $i <= (int)$review['so_sao'] ? '★' : '☆'; ?>
                                </span>
                            <?php endfor; ?>
                        </div>
                        <p><?php echo nl2br(h($review['noi_dung'])); ?></p>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>

            <button type="button" class="nut-thu-gon-danh-gia" id="nutThuGonDanhGia">
                Thu gọn đánh giá ⌃
            </button>
        </div>
    </div>
</section>

<script>
/*
|--------------------------------------------------------------------------
| DỮ LIỆU SÂN VÀ BẢNG GIÁ TỪ MYSQL
|--------------------------------------------------------------------------
*/
var courtData = <?php
    echo json_encode(
        $courts,
        JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
        | JSON_HEX_AMP
    );
?>;
var priceData = <?php
    echo json_encode(
        $priceData,
        JSON_UNESCAPED_UNICODE
        | JSON_HEX_TAG
        | JSON_HEX_APOS
        | JSON_HEX_QUOT
        | JSON_HEX_AMP
    );
?>;
/*
|--------------------------------------------------------------------------
| CẬP NHẬT THÔNG TIN SÂN KHI CHỌN SÂN KHÁC
|--------------------------------------------------------------------------
*/
(function () {
    var selectSan = document.getElementById('ma_san');
    var hinhAnhSan = document.getElementById('hinhAnhSan');
    var tenSan = document.getElementById('tenSanGioiThieu');
    var kieuSan = document.getElementById('kieuSanGioiThieu');
    var maSan = document.getElementById('maSanGioiThieu');
    var moTaSan = document.getElementById('moTaSanGioiThieu');
    var diaChiSan = document.getElementById('diaChiSanGioiThieu');
    var fallbackImage = '../Trang chủ banner/images/san1.jpg';
    function capNhatThongTinSan() {
        var courtId = selectSan.value;
        var court = courtData.find(function (item) {
            return String(item.ma_san) === String(courtId);
        });
        if (!court) {
            hinhAnhSan.src = fallbackImage;
            tenSan.textContent = 'Sân thể thao VAA';
            kieuSan.textContent = 'Chưa chọn sân';
            maSan.textContent = 'Chưa chọn';
            moTaSan.textContent = 'Thông tin sân đang được cập nhật.';
            diaChiSan.textContent = 'Chưa cập nhật địa chỉ.';
            return;
        }
        tenSan.textContent = court.ten_san || court.loai_san || 'Sân thể thao';
        kieuSan.textContent = court.kieu_san || 'Chưa cập nhật';
        maSan.textContent = '#' + court.ma_san;
        diaChiSan.textContent = court.dia_chi || 'Chưa cập nhật địa chỉ.';
        moTaSan.textContent = court.mo_ta || 'Chưa có mô tả cho sân này.';
        hinhAnhSan.src = court.hinh_anh_url || fallbackImage;
        hinhAnhSan.onerror = function () {
            this.onerror = null;
            this.src = fallbackImage;
        };
    }
    selectSan.addEventListener('change', capNhatThongTinSan);
    capNhatThongTinSan();
})();
/*
|--------------------------------------------------------------------------
| CHỌN ĐÚNG KHUNG GIỜ ĐÃ KHAI BÁO TRONG DATABASE
|--------------------------------------------------------------------------
*/
(function () {
    var selectSan = document.getElementById('ma_san');
    var ngay = document.getElementById('ngay');
    var gioBatDau = document.getElementById('gioBatDau');
    var gioKetThuc = document.getElementById('gioKetThuc');
    var hienThiSan = document.getElementById('hienThiSan');
    var hienThiNgay = document.getElementById('hienThiNgay');
    var hienThiGio = document.getElementById('hienThiGio');
    var hienThiSoGio = document.getElementById('hienThiSoGio');
    var hienThiThanhTien = document.getElementById('hienThiThanhTien');
    var noiDungBangGia = document.getElementById('noiDungBangGia');
    var thongBaoGia = document.getElementById('thongBaoGia');
    var maSanHidden = document.getElementById('maSanHidden');
    var maKhungGioHidden = document.getElementById('maKhungGioHidden');
    var btnAdd = document.getElementById('btnThemGio');
    var btnQuick = document.getElementById('btnThanhToanNhanh');

    function toMinutes(time) {
        if (!time) return 0;
        var parts = time.split(':');
        return Number(parts[0]) * 60 + Number(parts[1]);
    }
    function formatMoney(value) {
        return Math.round(value).toLocaleString('vi-VN') + 'đ';
    }
    function formatHours(value) {
        return Number.isInteger(value) ? value + ' giờ' : value.toLocaleString('vi-VN') + ' giờ';
    }
    function slotsForCourt() {
        return (priceData[String(selectSan.value)] || []).filter(function (slot) {
            return slot.status === 'Trống';
        });
    }
    function updatePriceTable() {
        var bands = priceData[String(selectSan.value)] || [];
        if (!selectSan.value) {
            noiDungBangGia.innerHTML = '<p>Vui lòng chọn sân để xem bảng giá.</p>';
            return;
        }
        if (!bands.length) {
            noiDungBangGia.innerHTML = '<p>Chưa có bảng giá cho sân này.</p>';
            return;
        }
        var html = '';
        bands.forEach(function (slot) {
            html += '<div class="nhom-gia"><div class="nhom-gia-thoigian">'
                + slot.start + ' - ' + slot.end
                + (slot.status !== 'Trống' ? ' (' + slot.status + ')' : '')
                + '</div><strong class="nhom-gia-tien">'
                + formatMoney(Number(slot.price)) + '/giờ</strong></div>';
        });
        noiDungBangGia.innerHTML = html;
    }
    function updateEndOptions(preferredEnd) {
        var candidates = slotsForCourt().filter(function (slot) {
            return slot.start === gioBatDau.value;
        });
        gioKetThuc.innerHTML = '<option value="">-- Chọn giờ kết thúc --</option>';
        candidates.forEach(function (slot) {
            var option = document.createElement('option');
            option.value = slot.end;
            option.textContent = slot.end;
            gioKetThuc.appendChild(option);
        });
        if (preferredEnd && candidates.some(function (slot) { return slot.end === preferredEnd; })) {
            gioKetThuc.value = preferredEnd;
        } else if (candidates.length) {
            gioKetThuc.value = candidates[0].end;
        }
    }
    function rebuildStartOptions() {
        var previousStart = gioBatDau.value;
        gioBatDau.innerHTML = '<option value="">-- Chọn khung giờ có sẵn --</option>';
        var slots = slotsForCourt();
        var starts = [];
        slots.forEach(function (slot) {
            if (starts.indexOf(slot.start) === -1) starts.push(slot.start);
        });
        starts.sort();
        starts.forEach(function (time) {
            var option = document.createElement('option');
            option.value = time;
            option.textContent = time;
            gioBatDau.appendChild(option);
        });
        if (starts.indexOf(previousStart) !== -1) gioBatDau.value = previousStart;
        else if (starts.length) gioBatDau.value = starts[0];
        updateEndOptions();
    }
    function calculateSelectedPrice() {
        var start = gioBatDau.value;
        var end = gioKetThuc.value;
        var slot = slotsForCourt().find(function (item) {
            return item.start === start && item.end === end;
        });
        if (!slot) {
            hienThiSoGio.textContent = '0 giờ';
            hienThiThanhTien.textContent = 'Chưa có giá';
            maKhungGioHidden.value = '';
            btnAdd.disabled = true;
            btnQuick.disabled = true;
            thongBaoGia.textContent = slotsForCourt().length
                ? 'Vui lòng chọn một khung giờ đang trống trong bảng giá.'
                : 'Sân này chưa có khung giờ đang mở trong cơ sở dữ liệu.';
            return;
        }
        var hours = (toMinutes(end) - toMinutes(start)) / 60;
        hienThiSoGio.textContent = formatHours(hours);
        hienThiThanhTien.textContent = formatMoney(hours * Number(slot.price));
        maKhungGioHidden.value = slot.slot_id;
        btnAdd.disabled = false;
        btnQuick.disabled = false;
        thongBaoGia.textContent = '';
    }
    function updateSummary() {
        var option = selectSan.options[selectSan.selectedIndex];
        hienThiSan.textContent = selectSan.value ? option.text : 'Chưa chọn';
        maSanHidden.value = selectSan.value;
        hienThiNgay.textContent = ngay.value || 'Chưa chọn';
        hienThiGio.textContent = (gioBatDau.value || '--:--') + ' – ' + (gioKetThuc.value || '--:--');
        calculateSelectedPrice();
    }
    function refresh() {
        updatePriceTable();
        rebuildStartOptions();
        updateSummary();
    }

    selectSan.addEventListener('change', refresh);
    ngay.addEventListener('change', updateSummary);
    gioBatDau.addEventListener('change', function () { updateEndOptions(); updateSummary(); });
    gioKetThuc.addEventListener('change', updateSummary);
    refresh();
})();
/*
|--------------------------------------------------------------------------
| HIỆU ỨNG THÊM SÂN VÀO GIỎ HÀNG
|--------------------------------------------------------------------------
*/
(function () {
    var form = document.getElementById('formDatSan');
    if (!form) return;

    var actionInput = document.getElementById('actionDatSan');
    var addButton = document.getElementById('btnThemGio');
    var cart = document.getElementById('gioHang');
    var cartCount = document.getElementById('cartCount');

    function showCartMessage(message, isError) {
        var toast = document.getElementById('cartToast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'cartToast';
            toast.className = 'cart-toast';
            toast.setAttribute('role', 'status');
            document.body.appendChild(toast);
        }
        toast.textContent = message;
        toast.classList.toggle('is-error', !!isError);
        toast.classList.add('is-visible');
        clearTimeout(toast._hideTimer);
        toast._hideTimer = setTimeout(function () {
            toast.classList.remove('is-visible');
        }, 2600);
    }

    function flyToCart(button, newCount) {
        if (!cart) {
            if (cartCount) cartCount.textContent = newCount;
            return;
        }

        var from = button.getBoundingClientRect();
        var to = cart.getBoundingClientRect();
        var dot = document.createElement('div');
        dot.className = 'hieu-ung-bay';
        dot.textContent = '+1';
        dot.style.left = (from.left + from.width / 2) + 'px';
        dot.style.top = (from.top + from.height / 2) + 'px';
        document.body.appendChild(dot);

        requestAnimationFrame(function () {
            dot.style.left = (to.left + to.width / 2) + 'px';
            dot.style.top = (to.top + to.height / 2) + 'px';
            dot.style.opacity = '0';
            dot.style.transform = 'translate(-50%, -50%) scale(.25)';
        });

        setTimeout(function () {
            dot.remove();
            if (cartCount) cartCount.textContent = newCount;
            cart.classList.remove('cart-bump');
            void cart.offsetWidth;
            cart.classList.add('cart-bump');
        }, 620);
    }

    form.addEventListener('submit', async function (event) {
        var button = event.submitter;
        if (!button) return;

        event.preventDefault();
        actionInput.value = button.id === 'btnThanhToanNhanh' ? 'quick_checkout' : 'add';

        // Giữ nguyên luồng thanh toán nhanh: POST và chuyển đến trang xác nhận đơn.
        if (button.id === 'btnThanhToanNhanh') {
            form.submit();
            return;
        }

        var originalText = addButton ? addButton.textContent : button.textContent;
        button.disabled = true;
        button.classList.add('is-loading');

        try {
            var response = await fetch(window.location.href.split('#')[0], {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            });

            var data = await response.json();

            // Máy chủ từ chối thao tác vì chưa đăng nhập: chuyển đến đăng nhập,
            // sau đó quay lại đúng sân/ngày đã chọn.
            if (response.status === 401 && data.redirect) {
                window.location.assign(data.redirect);
                return;
            }

            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Không thể thêm sân vào giỏ hàng.');
            }

            flyToCart(button, Number(data.cartCount) || 0);
            showCartMessage(data.message || 'Đã thêm sân vào giỏ hàng.', false);
        } catch (error) {
            showCartMessage(error.message || 'Có lỗi xảy ra. Vui lòng thử lại.', true);
        } finally {
            button.disabled = false;
            button.classList.remove('is-loading');
            if (addButton) addButton.textContent = originalText;
        }
    });
})();

/* MỞ RỘNG VÀ THU GỌN DANH SÁCH ĐÁNH GIÁ */
(function () {
    var btnOpen = document.getElementById('nutXemDanhGia');
    var btnClose = document.getElementById('nutThuGonDanhGia');
    var list = document.getElementById('danhSachDanhGia');
    var icon = document.getElementById('bieuTuongXemDanhGia');

    function openReviews() {
        list.hidden = false;
        btnOpen.setAttribute('aria-expanded', 'true');
        icon.textContent = '⌃';
    }

    function closeReviews() {
        list.hidden = true;
        btnOpen.setAttribute('aria-expanded', 'false');
        icon.textContent = '⌄';
    }

    btnOpen.addEventListener('click', function () {
        if (list.hidden) openReviews();
        else closeReviews();
    });

    btnClose.addEventListener('click', closeReviews);
})();

</script>
</body>
</html>