<?php
// config.php - فایل پیکربندی مرکزی پروژه

// نمایش خطاها (برای محیط توسعه مناسب است، در محیط پروداکشن غیرفعال کنید)
error_reporting(E_ALL);
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);

// شروع session با تنظیمات بهینه
if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_lifetime' => 86400, // 1 روز
        'cookie_secure'   => isset($_SERVER['HTTPS']), // فقط در HTTPS
        'cookie_httponly' => true, // جلوگیری از دسترسی جاوااسکریپت
        'cookie_samesite' => 'Lax', // محافظت در برابر برخی حملات CSRF
        'use_strict_mode' => true // استفاده از ID های سشن امن‌تر
    ]);
}

// تنظیمات CORS (Cross-Origin Resource Sharing) - در صورت نیاز تنظیم کنید
// header("Access-Control-Allow-Origin: ".($_ENV['ALLOWED_ORIGINS'] ?? $_SERVER['HTTP_ORIGIN'] ?? '*'));
// header("Access-Control-Allow-Credentials: true");
// header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
// header("Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN");

// بارگذاری Autoloader کامپوزر
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/ws-publisher.php';

// بارگذاری متغیرهای محیطی از فایل .env
try {
    $dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
    $dotenv->load();
    // اطمینان از وجود متغیرهای ضروری دیتابیس
    $dotenv->required(['DB_SERVERNAME', 'DB_USERNAME', 'DB_PASSWORD', 'DB_NAME', 'APP_KEY']);
} catch (Exception $e) {
    // در صورت عدم وجود فایل .env یا متغیرهای لازم، برنامه متوقف می‌شود
    die('خطا در بارگذاری فایل محیطی (.env): ' . $e->getMessage());
}

// --- Upload Directory Configuration ---
// فرض بر این است که پوشه 'uploads' در کنار 'automation_system' قرار دارد.
// اگر پوشه 'uploads' داخل 'automation_system' است، مسیر را به __DIR__ . '/uploads/' تغییر دهید.
define('UPLOAD_DIR_REL', 'uploads/'); // Relative path for URLs
define('UPLOAD_DIR_ABS', dirname(__DIR__) . '/uploads/'); // Absolute file system path

// --- File Upload Limits ---
define('MAX_FILE_SIZE', 15 * 1024 * 1024); // 15 MB

// --- Allowed File Extensions and MIME Types ---
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'txt', 'zip', 'mp3', 'wav', 'ogg', 'webm', 'm4a']);
define('ALLOWED_MIME_TYPES', [
    'image/jpeg', 'image/png', 'image/gif',
    'application/pdf',
    'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'text/plain',
    'application/zip',
    'audio/mpeg', 'audio/wav', 'audio/ogg', 'audio/webm', 'audio/mp4', 'audio/aac',
    'audio/x-wav', 'audio/wave', 'audio/x-pn-wav'
]);

define('ALLOWED_IMAGE_EXT', ['jpg', 'jpeg', 'png', 'gif']);
define('ALLOWED_AUDIO_EXT', ['mp3', 'wav', 'ogg', 'webm', 'm4a']);

// --- WebSocket Configuration ---
define('WS_URL', 'ws://localhost:8080');
define('WS_PUBLISH_URL', 'http://localhost:8081');
define('WS_PUBLISH_SECRET', 'your-secret-key-here-change-this');

// --- کلاس مدیریت پایگاه داده (Singleton) ---
class Database {
    private static $instance = null;
    private $connection;

    private function __construct() {
        try {
            $this->connection = new mysqli(
                $_ENV['DB_SERVERNAME'],
                $_ENV['DB_USERNAME'],
                $_ENV['DB_PASSWORD'],
                $_ENV['DB_NAME']
            );

            // بررسی خطای اتصال
            if ($this->connection->connect_error) {
                throw new Exception("Connection failed: " . $this->connection->connect_error);
            }

            // تنظیم انکدینگ ارتباط با دیتابیس
            $this->connection->set_charset("utf8mb4");

        } catch (Exception $e) {
            // ثبت خطا در لاگ و نمایش پیام عمومی به کاربر
            error_log('خطای اتصال به پایگاه داده: ' . $e->getMessage());
            die('خطا در اتصال به پایگاه داده. لطفاً بعداً تلاش کنید.');
        }
    }

    public static function getInstance() {
        if (!self::$instance) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->connection;
    }

    // بستن اتصال هنگام از بین رفتن آبجکت
	public function __destruct() {
		if ($this->connection && $this->connection->ping()) { // بررسی وضعیت اتصال
			$this->connection->close();
        }
    }
}
// ---------------------------------------

// --- کلاس ابزارهای امنیتی ---
class Security {

    /**
     * تولید یا بازیابی توکن CSRF از سشن.
     * @return string
     */
    public static function generateCsrfToken() {
        if (empty($_SESSION['csrf_token'])) {
            // در محیط توسعه از توکن ثابت استفاده می‌کنیم (برای راحتی تست)
            if (($_ENV['APP_ENV'] ?? 'production') === 'development') {
                $_SESSION['csrf_token'] = 'dev-csrf-token-' . md5($_ENV['APP_KEY'] ?? 'default-key');
            } else {
                // در محیط پروداکشن توکن تصادفی امن تولید می‌شود
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            }
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * اعتبارسنجی توکن CSRF ارسال شده با توکن داخل سشن.
     * @param string $token توکن ارسال شده از فرم
     * @return bool
     */
    public static function validateCsrfToken($token) {
        // اعتبارسنجی در محیط توسعه غیرفعال است (برای راحتی تست)
        if (($_ENV['APP_ENV'] ?? 'production') === 'development') {
            return true;
        }
        // در محیط پروداکشن مقایسه امن توکن ها انجام می‌شود
        return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * پاکسازی ورودی کاربر برای جلوگیری از XSS.
     * @param mixed $input ورودی (رشته یا آرایه)
     * @return mixed پاکسازی شده
     */
    public static function sanitizeInput($input) {
        if (is_array($input)) {
            // اگر ورودی آرایه باشد، تابع را روی تمام اعضا اعمال کن
            return array_map('self::sanitizeInput', $input);
        }
        // حذف فاصله های اضافی و تبدیل کاراکترهای خاص HTML
        return htmlspecialchars(trim((string)$input), ENT_QUOTES, 'UTF-8');
    }

    /* --- تابع قدیمی بررسی دسترسی (منسوخ شده با سیستم جدید) ---
    (تغییر 3: کامنت شدن تابع قدیمی checkAccess)
    public static function checkAccess($permissionKey, $userData) {
        // این تابع بر اساس ستون های بولین قدیمی کار می کرد و دیگر کاربرد ندارد
        if ($userData === null || !is_array($userData)) {
            return false;
        }
        return isset($userData[$permissionKey]) &&
               ($userData[$permissionKey] == 1 || $userData[$permissionKey] === true || $userData[$permissionKey] === '1');
    }
    */

    /**
     * بررسی می‌کند آیا کاربر لاگین شده دسترسی مشخصی را دارد یا خیر (بر اساس سیستم RBAC جدید).
     * @param string $requiredPermission کلید دسترسی مورد نیاز (permission_key)
     * @return bool
     */
    public static function hasPermission(string $requiredPermission): bool {
        // اگر سشن فعال نیست، فعالش کن (احتیاطی)
        if (session_status() == PHP_SESSION_NONE) {
            session_start();
        }

        // --- شرط مخصوص ادمین در اینجا "نباید" باشد ---

        // بررسی وجود سشن و آرایه دسترسی‌های کاربر
        if (!isset($_SESSION['user_permissions']) || !is_array($_SESSION['user_permissions'])) {
            // کاربر لاگین نکرده یا دسترسی‌ها در سشن او بارگذاری نشده‌اند
            error_log("Permission check failed: user_permissions not set in session for user ID: " . ($_SESSION['user_id'] ?? 'N/A') . " checking for: " . $requiredPermission);
            return false;
        }

        // بررسی وجود دسترسی مورد نیاز در آرایه دسترسی‌های کاربر
        $hasAccess = in_array($requiredPermission, $_SESSION['user_permissions']);

        // لاگ برای دیباگ (اختیاری)
        // if(!$hasAccess){
        //     error_log("Permission '{$requiredPermission}' denied for user ID: " . ($_SESSION['user_id'] ?? 'N/A') . ". User Permissions: " . print_r($_SESSION['user_permissions'], true));
        // }

        return $hasAccess;
    }

}
// -----------------------------

// --- کلاس ابزارهای کاربردی ---
class Utilities {
    /**
     * ریدایرکت کاربر به URL دیگر همراه با نمایش پیام فلش.
     * @param string $url
     * @param string $message
     * @param string $type (success, danger, warning, info)
     */
    public static function redirectWithMessage($url, $message, $type = 'success') {
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $type;
        // پاک کردن بافر خروجی قبل از ارسال هدر Location
        ob_start(); // شروع بافرینگ خروجی
        header("Location: $url");
        ob_end_flush(); // ارسال خروجی و پایان بافرینگ
        exit();
    }

    /**
     * نمایش پیام فلش ذخیره شده در سشن (در صورت وجود).
     */
    public static function displayFlashMessage() {
        if (isset($_SESSION['flash_message'])) {
            $message = Security::sanitizeInput($_SESSION['flash_message']); // پاکسازی پیام قبل از نمایش
            $type = Security::sanitizeInput($_SESSION['flash_type'] ?? 'info');
            // استفاده از کلاس های alert بوت استرپ (یا CSS خودتان)
            echo "<div class='alert alert-{$type}'>{$message}</div>";
            // حذف پیام از سشن پس از نمایش
            unset($_SESSION['flash_message'], $_SESSION['flash_type']);
        }
    }

    /**
     * ثبت لاگ فعالیت کاربران.
     * @param string $action شرح فعالیت
     * @param string $details جزئیات بیشتر (اختیاری)
     */
    public static function logActivity($action, $details = '') {
        $userId = $_SESSION['user_id'] ?? 'guest';
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'UNKNOWN';
        $logMessage = sprintf(
            "[%s] User: %s, IP: %s, Action: %s, Details: %s\n",
            date('Y-m-d H:i:s'), // فرمت تاریخ و زمان
            $userId,
            $ip,
            $action,
            $details
        );
        // لاگ در فایل activity.log در پوشه logs
        // اطمینان از وجود پوشه لاگ
         if (!file_exists(__DIR__ . '/logs')) {
            mkdir(__DIR__ . '/logs', 0755, true);
        }
        error_log($logMessage, 3, __DIR__ . '/logs/activity.log');
    }
}
// -------------------------

/**
 * تابع برای واکشی اطلاعات کاربر از پایگاه داده.
 * این تابع به عنوان یک ابزار کمکی در سراسر برنامه قابل استفاده است.
 * @param int $userId شناسه کاربری
 * @param mysqli $conn شیء اتصال به پایگاه داده
 * @return array|null اطلاعات کاربر یا null در صورت عدم یافتن
 */
if (!function_exists('getUserData')) {
    function getUserData($userId, $conn) {
        $stmt = $conn->prepare("SELECT id, username, full_name, profile_image FROM users WHERE id = ?");
        if (!$stmt) {
            error_log("Prepare failed in getUserData: " . $conn->error);
            return null;
        }
        $stmt->bind_param("i", $userId);
        if (!$stmt->execute()) {
            error_log("Execute failed in getUserData: " . $stmt->error);
            return null;
        }
        $result = $stmt->get_result();
        $user = $result->fetch_assoc();
        $stmt->close();
        return $user;
    }
}


// تنظیم منطقه زمانی سرور
date_default_timezone_set('Asia/Baghdad');

// تولید توکن CSRF در هر بار بارگذاری اسکریپت (اگر وجود نداشته باشد)
Security::generateCsrfToken();

?>
