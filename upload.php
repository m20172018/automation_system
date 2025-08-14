<?php
require_once __DIR__ . '/includes/config.php';

// بررسی لاگین بودن کاربر
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required']);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_FILES['file'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No file uploaded']);
    exit();
}

$file = $_FILES['file'];
$current_user_id = (int)$_SESSION['user_id'];

// بررسی خطاهای آپلود
if ($file['error'] !== UPLOAD_ERR_OK) {
    $error_messages = [
        UPLOAD_ERR_INI_SIZE => 'فایل بیش از حد مجاز بزرگ است',
        UPLOAD_ERR_FORM_SIZE => 'فایل بیش از حد مجاز بزرگ است',
        UPLOAD_ERR_PARTIAL => 'فایل به طور کامل آپلود نشد',
        UPLOAD_ERR_NO_FILE => 'هیچ فایلی انتخاب نشده',
        UPLOAD_ERR_NO_TMP_DIR => 'پوشه موقت یافت نشد',
        UPLOAD_ERR_CANT_WRITE => 'خطا در نوشتن فایل',
        UPLOAD_ERR_EXTENSION => 'آپلود فایل توسط افزونه متوقف شد'
    ];
    
    $error = $error_messages[$file['error']] ?? 'خطای نامشخص در آپلود فایل';
    echo json_encode(['success' => false, 'error' => $error]);
    exit();
}

// بررسی اندازه فایل
if ($file['size'] > MAX_FILE_SIZE) {
    echo json_encode(['success' => false, 'error' => 'فایل بیش از حد مجاز بزرگ است']);
    exit();
}

// بررسی نوع فایل
$file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$mime_type = mime_content_type($file['tmp_name']);

$allowed_audio_extensions = ['mp3', 'wav', 'ogg', 'm4a', 'webm'];
$allowed_audio_mime_types = [
    'audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/x-m4a', 'audio/webm',
    'audio/x-wav', 'audio/wave', 'audio/x-pn-wav', 'audio/mp4', 'audio/aac'
];

if (
    !in_array($file_extension, array_merge(ALLOWED_EXTENSIONS, $allowed_audio_extensions)) ||
    !in_array($mime_type, array_merge(ALLOWED_MIME_TYPES, $allowed_audio_mime_types))
) {
    echo json_encode(['success' => false, 'error' => 'نوع فایل مجاز نیست']);
    exit();
}

// ایجاد پوشه آپلود در صورت عدم وجود
if (!file_exists(UPLOAD_DIR_ABS)) {
    if (!mkdir(UPLOAD_DIR_ABS, 0755, true)) {
        echo json_encode(['success' => false, 'error' => 'خطا در ایجاد پوشه آپلود']);
        exit();
    }
}

// ایجاد پوشه ماهانه
$monthly_dir = date('Y/m');
$upload_path = UPLOAD_DIR_ABS . $monthly_dir . '/';
if (!file_exists($upload_path)) {
    if (!mkdir($upload_path, 0755, true)) {
        echo json_encode(['success' => false, 'error' => 'خطا در ایجاد پوشه ماهانه']);
        exit();
    }
}

// تولید نام فایل منحصر به فرد
$file_name = uniqid('file_' . $current_user_id . '_') . '.' . $file_extension;
$full_path = $upload_path . $file_name;
$relative_path = UPLOAD_DIR_REL . $monthly_dir . '/' . $file_name;

// انتقال فایل
if (!move_uploaded_file($file['tmp_name'], $full_path)) {
    echo json_encode(['success' => false, 'error' => 'خطا در ذخیره فایل']);
    exit();
}

// تعیین نوع پیام بر اساس فایل
$message_type = 'file';
if (in_array($file_extension, ALLOWED_IMAGE_EXT)) {
    $message_type = 'image';
} elseif (in_array($file_extension, $allowed_audio_extensions)) {
    $message_type = 'audio';
}

// ثبت لاگ آپلود
Utilities::logActivity('file_upload', "File uploaded: {$file['name']} ({$file['size']} bytes)");

echo json_encode([
    'success' => true,
    'file_path' => $relative_path,
    'file_name' => $file['name'],
    'file_size' => $file['size'],
    'message_type' => $message_type
]);
?>