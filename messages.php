<?php
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/ws-publisher.php';
require_once __DIR__ . '/includes/message_template.php';

if (session_status() === PHP_SESSION_NONE) session_start();

// بررسی لاگین بودن کاربر
if (!isset($_SESSION['user_id'])) {
    if (isset($_POST['action'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Authentication required', 'redirect' => 'login.php']);
        exit();
    }
    header('Location: login.php');
    exit();
}

$conn = Database::getInstance()->getConnection();
$current_user_id = (int)$_SESSION['user_id'];

// --- توابع کمکی ---

function getUserData(int $userId, mysqli $conn): ?array {
    $stmt = $conn->prepare("SELECT id, username, full_name, profile_image, is_online, last_seen FROM users WHERE id = ?");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($user = $result->fetch_assoc()) {
        $user['profile_image'] = $user['profile_image'] ?: 'assets/images/default-profile.png';
        return $user;
    }
    return null;
}

function getUserOnlineStatus(array $user): string {
    if ($user['is_online']) {
        return "آنلاین";
    }
    if ($user['last_seen']) {
        try {
            $last_seen = new DateTime($user['last_seen']);
            $now = new DateTime();
            $diff = $now->diff($last_seen);
            if ($diff->days > 0) return "آخرین بازدید " . $diff->days . " روز پیش";
            if ($diff->h > 0) return "آخرین بازدید " . $diff->h . " ساعت پیش";
            if ($diff->i > 0) return "آخرین بازدید " . $diff->i . " دقیقه پیش";
            return "آخرین بازدید لحظاتی پیش";
        } catch (Exception $e) {
            return "آفلاین";
        }
    }
    return "آفلاین";
}

// --- API Endpoint (Handle AJAX requests) ---
if (isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];
    $chat_id_param = $_POST['chat_id'] ?? '';
    $is_group = str_starts_with($chat_id_param, 'g_');
    $target_id = (int)substr($chat_id_param, 2);

    switch ($action) {
        case 'send_message':
            $message_content = trim($_POST['message'] ?? '');
            $reply_to = isset($_POST['reply_to']) && !empty($_POST['reply_to']) ? (int)$_POST['reply_to'] : null;
            $file_path = isset($_POST['file_path']) ? trim($_POST['file_path']) : null;
            $message_type = 'text';

            if ($file_path) {
                $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
                $image_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                $audio_exts = ['mp3', 'wav', 'ogg', 'm4a', 'webm'];
                if (in_array($ext, $image_exts)) $message_type = 'image';
                elseif (in_array($ext, $audio_exts)) $message_type = 'audio';
                else $message_type = 'file';
            }
            
            if (empty($message_content) && empty($file_path)) {
                echo json_encode(['success' => false, 'error' => 'پیام نمی‌تواند خالی باشد']);
                exit();
            }

            $conn->begin_transaction();
            try {
                $query = "INSERT INTO messages (sender_id, receiver_id, group_id, message_content, message_type, file_path, reply_to_message_id) VALUES (?, ?, ?, ?, ?, ?, ?)";
                $stmt = $conn->prepare($query);
                if (!$stmt) {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                $receiver_id = !$is_group ? $target_id : null;
                $group_id = $is_group ? $target_id : null;
                $stmt->bind_param("iiisssi", $current_user_id, $receiver_id, $group_id, $message_content, $message_type, $file_path, $reply_to);
                if (!$stmt->execute()) {
                    throw new Exception("Execute failed: " . $stmt->error);
                }
                $message_id = $conn->insert_id;

                $msg_stmt = $conn->prepare("
                    SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar,
                           rm.message_content as reply_content, ru.full_name as reply_sender_name
                    FROM messages m
                    JOIN users u ON m.sender_id = u.id
                    LEFT JOIN messages rm ON m.reply_to_message_id = rm.message_id
                    LEFT JOIN users ru ON rm.sender_id = ru.id
                    WHERE m.message_id = ?
                ");
                if (!$msg_stmt) {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                $msg_stmt->bind_param('i', $message_id);
                if (!$msg_stmt->execute()) {
                    throw new Exception("Execute failed: " . $msg_stmt->error);
                }
                $message_data = $msg_stmt->get_result()->fetch_assoc();
                $message_data['chat_id'] = $chat_id_param;
                $message_data['sender_avatar'] = $message_data['sender_avatar'] ?: 'assets/images/default-profile.png';

                $recipients = [];
                if ($is_group) {
                    $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                    if (!$mem_stmt) {
                        throw new Exception("Prepare failed: " . $conn->error);
                    }
                    $mem_stmt->bind_param('i', $target_id);
                    if (!$mem_stmt->execute()) {
                        throw new Exception("Execute failed: " . $mem_stmt->error);
                    }
                    $members = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $recipients = array_column($members, 'user_id');
                } else {
                    $recipients = [$current_user_id, $target_id];
                }

                WebSocketPublisher::publish('new_message', $message_data, $recipients);
                $conn->commit();
                echo json_encode(['success' => true, 'message' => $message_data]);

            } catch (Exception $e) {
                $conn->rollback();
                error_log("Send Message Error: " . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'خطا در سرور هنگام ارسال پیام: ' . $e->getMessage()]);
            }
            exit();

        case 'edit_message':
            $message_id = (int)($_POST['message_id'] ?? 0);
            $new_content = trim($_POST['message_content'] ?? '');
            
            if (empty($new_content)) {
                echo json_encode(['success' => false, 'error' => 'پیام نمی‌تواند خالی باشد']);
                exit();
            }
            
            $stmt = $conn->prepare("UPDATE messages SET message_content = ?, is_edited = 1, edited_at = NOW() WHERE message_id = ? AND sender_id = ?");
            if (!$stmt) {
                echo json_encode(['success' => false, 'error' => 'خطا در آماده‌سازی کوئری']);
                exit();
            }
            $stmt->bind_param('sii', $new_content, $message_id, $current_user_id);
            
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                // Publish WebSocket event
                $msg_stmt = $conn->prepare("
                    SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar
                    FROM messages m
                    JOIN users u ON m.sender_id = u.id
                    WHERE m.message_id = ?
                ");
                if ($msg_stmt) {
                    $msg_stmt->bind_param('i', $message_id);
                    if ($msg_stmt->execute()) {
                        $message_data = $msg_stmt->get_result()->fetch_assoc();
                        $message_data['chat_id'] = $chat_id_param;
                        $message_data['sender_avatar'] = $message_data['sender_avatar'] ?: 'assets/images/default-profile.png';
                        
                        $recipients = [];
                        if ($message_data['group_id']) {
                            $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                            $mem_stmt->bind_param('i', $message_data['group_id']);
                            $mem_stmt->execute();
                            $members = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                            $recipients = array_column($members, 'user_id');
                        } else {
                            $recipients = [$current_user_id, $message_data['receiver_id']];
                        }
                        
                        WebSocketPublisher::publish('message_edited', $message_data, $recipients);
                    }
                }
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'پیام یافت نشد یا شما مجاز به ویرایش آن نیستید']);
            }
            exit();

        case 'delete_message':
            $message_id = (int)($_POST['message_id'] ?? 0);
            
            $stmt = $conn->prepare("UPDATE messages SET is_deleted = 1 WHERE message_id = ? AND sender_id = ?");
            $stmt->bind_param('ii', $message_id, $current_user_id);
            
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                // Publish WebSocket event
                $msg_stmt = $conn->prepare("
                    SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar
                    FROM messages m
                    JOIN users u ON m.sender_id = u.id
                    WHERE m.message_id = ?
                ");
                if ($msg_stmt) {
                    $msg_stmt->bind_param('i', $message_id);
                    if ($msg_stmt->execute()) {
                        $message_data = $msg_stmt->get_result()->fetch_assoc();
                        $message_data['chat_id'] = $chat_id_param;
                        $message_data['sender_avatar'] = $message_data['sender_avatar'] ?: 'assets/images/default-profile.png';
                        
                        $recipients = [];
                        if ($message_data['group_id']) {
                            $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                            $mem_stmt->bind_param('i', $message_data['group_id']);
                            $mem_stmt->execute();
                            $members = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                            $recipients = array_column($members, 'user_id');
                        } else {
                            $recipients = [$current_user_id, $message_data['receiver_id']];
                        }
                        
                        WebSocketPublisher::publish('message_deleted', $message_data, $recipients);
                    }
                }
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'error' => 'پیام یافت نشد یا شما مجاز به حذف آن نیستید']);
            }
            exit();
        
        case 'get_users_for_group':
            $stmt = $conn->prepare("SELECT id, full_name, profile_image FROM users WHERE id != ?");
            $stmt->bind_param('i', $current_user_id);
            $stmt->execute();
            $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(['success' => true, 'users' => $users]);
            exit();

        case 'get_users_not_in_group':
            if (!$is_group) {
                echo json_encode(['success' => false, 'error' => 'این عملیات فقط برای گروه‌ها امکان‌پذیر است']);
                exit();
            }
            $stmt = $conn->prepare("SELECT u.id, u.full_name, u.profile_image
                                     FROM users u
                                     WHERE u.id != ? AND u.id NOT IN (
                                         SELECT gm.user_id FROM group_members gm WHERE gm.group_id = ?
                                     )
                                     ORDER BY u.full_name");
            $stmt->bind_param('ii', $current_user_id, $target_id);
            $stmt->execute();
            $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(['success' => true, 'users' => $users]);
            exit();
            
        case 'get_all_users':
            $stmt = $conn->prepare("SELECT id, full_name, profile_image FROM users WHERE id != ? ORDER BY full_name");
            $stmt->bind_param('i', $current_user_id);
            $stmt->execute();
            $users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            echo json_encode(['success' => true, 'users' => $users]);
            exit();
            
        case 'add_group_members':
            if (!$is_group) {
                echo json_encode(['success' => false, 'error' => 'این عملیات فقط برای گروه‌ها امکان‌پذیر است']);
                exit();
            }
            
            $members_json = $_POST['members'] ?? '[]';
            $members = json_decode($members_json, true);
            
            if (empty($members)) {
                echo json_encode(['success' => false, 'error' => 'هیچ عضوی انتخاب نشده است']);
                exit();
            }
            
            // Check if current user is group creator
            $creator_stmt = $conn->prepare("SELECT creator_id FROM groups WHERE group_id = ?");
            $creator_stmt->bind_param("i", $target_id);
            $creator_stmt->execute();
            $group_info = $creator_stmt->get_result()->fetch_assoc();
            
            if (!$group_info || $group_info['creator_id'] != $current_user_id) {
                echo json_encode(['success' => false, 'error' => 'شما مجاز به افزودن عضو نیستید']);
                exit();
            }
            
            $conn->begin_transaction();
            try {
                $member_stmt = $conn->prepare("INSERT IGNORE INTO group_members (group_id, user_id) VALUES (?, ?)");
                if (!$member_stmt) {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                
                foreach ($members as $member_id) {
                    $member_stmt->bind_param('ii', $target_id, (int)$member_id);
                    if (!$member_stmt->execute()) {
                        throw new Exception("Execute failed: " . $member_stmt->error);
                    }
                }
                
                $conn->commit();
                // publish group update with new member count
                $cnt_stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM group_members WHERE group_id = ?");
                $cnt_stmt->bind_param('i', $target_id);
                $cnt_stmt->execute();
                $cnt_res = $cnt_stmt->get_result()->fetch_assoc();
                $member_count = (int)($cnt_res['cnt'] ?? 0);

                // recipients are group members (including newly added); notify all
                $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                $mem_stmt->bind_param('i', $target_id);
                $mem_stmt->execute();
                $mem_rows = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $recipients = array_column($mem_rows, 'user_id');
                WebSocketPublisher::publish('group_update', [
                    'group_id' => $target_id,
                    'member_count' => $member_count
                ], $recipients);

                echo json_encode(['success' => true, 'member_count' => $member_count]);
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(['success' => false, 'error' => 'خطا در افزودن عضو: ' . $e->getMessage()]);
            }
            exit();

        case 'create_group':
            $group_name = trim($_POST['group_name'] ?? '');
            $members_json = $_POST['members'] ?? '[]';
            $members = json_decode($members_json, true);

            if (empty($group_name) || empty($members)) {
                echo json_encode(['success' => false, 'error' => 'نام گروه و حداقل یک عضو الزامی است.']);
                exit();
            }

            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("INSERT INTO groups (group_name, creator_id) VALUES (?, ?)");
                if (!$stmt) {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                $stmt->bind_param('si', $group_name, $current_user_id);
                if (!$stmt->execute()) {
                    throw new Exception("Execute failed: " . $stmt->error);
                }
                $group_id = $conn->insert_id;

                $all_members = array_unique(array_merge([$current_user_id], $members));
                $member_stmt = $conn->prepare("INSERT INTO group_members (group_id, user_id) VALUES (?, ?)");
                if (!$member_stmt) {
                    throw new Exception("Prepare failed: " . $conn->error);
                }
                
                foreach ($all_members as $member_id) {
                    $member_stmt->bind_param('ii', $group_id, (int)$member_id);
                    if (!$member_stmt->execute()) {
                        throw new Exception("Execute failed: " . $member_stmt->error);
                    }
                }
                
                $conn->commit();
                
                // Publish WebSocket event
                WebSocketPublisher::publish('group_created', [
                    'group_id' => $group_id,
                    'group_name' => $group_name,
                    'creator_id' => $current_user_id,
                    'members' => $all_members
                ], $all_members);
                
                echo json_encode(['success' => true, 'group_id' => $group_id]);
            } catch (Exception $e) {
                $conn->rollback();
                error_log("Create group error: " . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'خطا در ایجاد گروه: ' . $e->getMessage()]);
            }
            exit();

        case 'get_chat_info':
            if (empty($chat_id_param)) {
                echo json_encode(['success' => false, 'error' => 'شناسه چت نامعتبر است']);
                exit();
            }
            $info = [];
            if ($is_group) {
                $stmt = $conn->prepare("SELECT g.*, u.full_name as creator_name, (SELECT COUNT(*) FROM group_members WHERE group_id = g.group_id) as member_count FROM groups g JOIN users u ON g.creator_id = u.id WHERE g.group_id = ?");
                $stmt->bind_param("i", $target_id);
                $stmt->execute();
                $group_info = $stmt->get_result()->fetch_assoc();
                if ($group_info) {
                    $info = [
                        'type' => 'group',
                        'id' => $group_info['group_id'],
                        'name' => $group_info['group_name'],
                        'avatar' => $group_info['group_avatar'] ?: 'assets/images/default-group.png',
                        'creator_id' => $group_info['creator_id'],
                        'creator_name' => $group_info['creator_name'],
                        'member_count' => $group_info['member_count'],
                        'is_creator' => $group_info['creator_id'] == $current_user_id,
                        'members' => []
                    ];
                    $mem_stmt = $conn->prepare("SELECT u.id, u.full_name, u.profile_image FROM users u JOIN group_members gm ON u.id = gm.user_id WHERE gm.group_id = ?");
                    $mem_stmt->bind_param('i', $target_id);
                    $mem_stmt->execute();
                    $members_res = $mem_stmt->get_result();
                    while($member = $members_res->fetch_assoc()) {
                        $member['profile_image'] = $member['profile_image'] ?: 'assets/images/default-profile.png';
                        $info['members'][] = $member;
                    }
                }
            } else {
                $user_info = getUserData($target_id, $conn);
                if ($user_info) {
                     $info = [
                        'type' => 'user',
                        'id' => $user_info['id'],
                        'name' => $user_info['full_name'],
                        'avatar' => $user_info['profile_image'],
                        'online_status' => getUserOnlineStatus($user_info)
                    ];
                }
            }
            if (!empty($info)) {
                echo json_encode(['success' => true, 'chat_info' => $info]);
            } else {
                echo json_encode(['success' => false, 'error' => 'اطلاعات یافت نشد']);
            }
            exit();

        case 'search_chats':
            $search_term = trim($_POST['search_term'] ?? '');
            if (empty($search_term)) {
                echo json_encode(['success' => false, 'error' => 'عبارت جستجو الزامی است']);
                exit();
            }
            
            $search_pattern = '%' . $search_term . '%';
            
            // Search in user chats
            $user_search_stmt = $conn->prepare("
                SELECT DISTINCT u.id, u.full_name, u.profile_image
                FROM users u
                JOIN messages m ON (m.sender_id = u.id OR m.receiver_id = u.id)
                WHERE (m.sender_id = ? OR m.receiver_id = ?) 
                AND u.id != ? 
                AND u.full_name LIKE ?
                ORDER BY u.full_name
            ");
            $user_search_stmt->bind_param('iiis', $current_user_id, $current_user_id, $current_user_id, $search_pattern);
            $user_search_stmt->execute();
            $user_results = $user_search_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            
            // Search in group chats
            $group_search_stmt = $conn->prepare("
                SELECT DISTINCT g.group_id, g.group_name, g.group_avatar
                FROM groups g
                JOIN group_members gm ON g.group_id = gm.group_id
                WHERE gm.user_id = ? AND g.group_name LIKE ?
                ORDER BY g.group_name
            ");
            $group_search_stmt->bind_param('is', $current_user_id, $search_pattern);
            $group_search_stmt->execute();
            $group_results = $group_search_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            
            $results = [];
            foreach ($user_results as $user) {
                $results[] = [
                    'id' => 'u_' . $user['id'],
                    'name' => $user['full_name'],
                    'avatar' => $user['profile_image'] ?: 'assets/images/default-profile.png'
                ];
            }
            foreach ($group_results as $group) {
                $results[] = [
                    'id' => 'g_' . $group['group_id'],
                    'name' => $group['group_name'],
                    'avatar' => $group['group_avatar'] ?: 'assets/images/default-group.png'
                ];
            }
            
            echo json_encode(['success' => true, 'results' => $results]);
            exit();
            
        case 'search_messages_in_chat':
            $search_term = trim($_POST['search_term'] ?? '');
            if (!search_term || search_term.trim() === '') {
                echo json_encode(['success' => false, 'error' => 'عبارت جستجو الزامی است']);
                exit();
            }
            
            $search_pattern = '%' . $search_term . '%';
            $messages = [];
            
            if ($is_group) {
                $stmt = $conn->prepare("
                    SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar
                    FROM messages m 
                    JOIN users u ON m.sender_id = u.id 
                    WHERE m.group_id = ? AND m.is_deleted = 0 
                    AND (m.message_content LIKE ? OR u.full_name LIKE ?)
                    ORDER BY m.timestamp DESC 
                    LIMIT 50
                ");
                $stmt->bind_param('iss', $target_id, $search_pattern, $search_pattern);
            } else {
                $stmt = $conn->prepare("
                    SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar
                    FROM messages m 
                    JOIN users u ON m.sender_id = u.id 
                    WHERE ((m.sender_id = ? AND m.receiver_id = ?) OR (m.sender_id = ? AND m.receiver_id = ?)) 
                    AND m.is_deleted = 0 
                    AND (m.message_content LIKE ? OR u.full_name LIKE ?)
                    ORDER BY m.timestamp DESC 
                    LIMIT 50
                ");
                $stmt->bind_param('iiiiiss', $current_user_id, $target_id, $target_id, $current_user_id, $search_pattern, $search_pattern);
            }
            
            $stmt->execute();
            $result = $stmt->get_result();
            while($row = $result->fetch_assoc()) {
                $row['sender_avatar'] = $row['sender_avatar'] ?: 'assets/images/default-profile.png';
                $messages[] = $row;
            }
            
            echo json_encode(['success' => true, 'results' => $messages]);
            exit();
            
        case 'remove_group_member':
            if (!$is_group) {
                echo json_encode(['success' => false, 'error' => 'این عملیات فقط برای گروه‌ها امکان‌پذیر است']);
                exit();
            }
            
            $member_id = (int)($_POST['user_id'] ?? 0);
            if (!$member_id) {
                echo json_encode(['success' => false, 'error' => 'شناسه کاربر نامعتبر است']);
                exit();
            }
            
            // Check if current user is group creator
            $creator_stmt = $conn->prepare("SELECT creator_id FROM groups WHERE group_id = ?");
            $creator_stmt->bind_param("i", $target_id);
            $creator_stmt->execute();
            $group_info = $creator_stmt->get_result()->fetch_assoc();
            
            if (!$group_info || $group_info['creator_id'] != $current_user_id) {
                echo json_encode(['success' => false, 'error' => 'شما مجاز به حذف اعضا نیستید']);
                exit();
            }
            
            // Remove member
            $remove_stmt = $conn->prepare("DELETE FROM group_members WHERE group_id = ? AND user_id = ?");
            $remove_stmt->bind_param("ii", $target_id, $member_id);
            
            if ($remove_stmt->execute()) {
                // publish group update with new member count
                $cnt_stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM group_members WHERE group_id = ?");
                $cnt_stmt->bind_param('i', $target_id);
                $cnt_stmt->execute();
                $cnt_res = $cnt_stmt->get_result()->fetch_assoc();
                $member_count = (int)($cnt_res['cnt'] ?? 0);

                $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                $mem_stmt->bind_param('i', $target_id);
                $mem_stmt->execute();
                $mem_rows = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $recipients = array_column($mem_rows, 'user_id');
                WebSocketPublisher::publish('group_update', [
                    'group_id' => $target_id,
                    'member_count' => $member_count
                ], $recipients);

                echo json_encode(['success' => true, 'member_count' => $member_count]);
            } else {
                echo json_encode(['success' => false, 'error' => 'خطا در حذف عضو']);
            }
            exit();
            
        case 'delete_group':
            if (!$is_group) {
                echo json_encode(['success' => false, 'error' => 'این عملیات فقط برای گروه‌ها امکان‌پذیر است']);
                exit();
            }
            
            // Check if current user is group creator
            $creator_stmt = $conn->prepare("SELECT creator_id FROM groups WHERE group_id = ?");
            $creator_stmt->bind_param("i", $target_id);
            $creator_stmt->execute();
            $group_info = $creator_stmt->get_result()->fetch_assoc();
            
            if (!$group_info || $group_info['creator_id'] != $current_user_id) {
                echo json_encode(['success' => false, 'error' => 'شما مجاز به حذف گروه نیستید']);
                exit();
            }
            
            $conn->begin_transaction();
            try {
                // Delete group members
                $delete_members = $conn->prepare("DELETE FROM group_members WHERE group_id = ?");
                $delete_members->bind_param("i", $target_id);
                $delete_members->execute();
                
                // Delete group messages
                $delete_messages = $conn->prepare("DELETE FROM messages WHERE group_id = ?");
                $delete_messages->bind_param("i", $target_id);
                $delete_messages->execute();
                
                // Delete group
                $delete_group = $conn->prepare("DELETE FROM groups WHERE group_id = ?");
                $delete_group->bind_param("i", $target_id);
                $delete_group->execute();
                
                $conn->commit();
                // notify users that group deleted
                $recipients = [];
                $stmtUsers = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                $stmtUsers->bind_param('i', $target_id);
                $stmtUsers->execute();
                $usersRes = $stmtUsers->get_result()->fetch_all(MYSQLI_ASSOC);
                $recipients = array_column($usersRes, 'user_id');
                WebSocketPublisher::publish('group_update', [
                    'group_id' => $target_id,
                    'deleted' => true
                ], $recipients);

                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                $conn->rollback();
                echo json_encode(['success' => false, 'error' => 'خطا در حذف گروه']);
            }
            exit();

        case 'update_group_avatar':
            if (!$is_group) {
                echo json_encode(['success' => false, 'error' => 'این عملیات فقط برای گروه‌ها امکان‌پذیر است']);
                exit();
            }
            $image_path = trim($_POST['image_path'] ?? '');
            if ($image_path === '') {
                echo json_encode(['success' => false, 'error' => 'مسیر تصویر نامعتبر است']);
                exit();
            }
            // verify current user is creator
            $creator_stmt = $conn->prepare("SELECT creator_id FROM groups WHERE group_id = ?");
            $creator_stmt->bind_param('i', $target_id);
            $creator_stmt->execute();
            $group_info = $creator_stmt->get_result()->fetch_assoc();
            if (!$group_info || $group_info['creator_id'] != $current_user_id) {
                echo json_encode(['success' => false, 'error' => 'فقط سازنده گروه می‌تواند تصویر را تغییر دهد']);
                exit();
            }
            $stmt = $conn->prepare("UPDATE groups SET group_avatar = ? WHERE group_id = ?");
            $stmt->bind_param('si', $image_path, $target_id);
            if ($stmt->execute()) {
                // publish group update with new avatar
                $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                $mem_stmt->bind_param('i', $target_id);
                $mem_stmt->execute();
                $mem_rows = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $recipients = array_column($mem_rows, 'user_id');
                WebSocketPublisher::publish('group_update', [
                    'group_id' => $target_id,
                    'avatar_url' => $image_path
                ], $recipients);

                echo json_encode(['success' => true, 'avatar' => $image_path]);
            } else {
                echo json_encode(['success' => false, 'error' => 'ذخیره تصویر گروه ناموفق بود']);
            }
            exit();

        case 'get_chats_for_forward':
            $stmt = $conn->prepare("
                SELECT DISTINCT u.id, u.full_name as name, u.profile_image as avatar, 'user' as type
                FROM users u
                JOIN messages m ON (m.sender_id = u.id OR m.receiver_id = u.id)
                WHERE (m.sender_id = ? OR m.receiver_id = ?) 
                AND u.id != ?
                UNION
                SELECT g.group_id as id, g.group_name as name, g.group_avatar as avatar, 'group' as type
                FROM groups g
                JOIN group_members gm ON g.group_id = gm.group_id
                WHERE gm.user_id = ?
            ");
            $stmt->bind_param('iiii', $current_user_id, $current_user_id, $current_user_id, $current_user_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $chats = [];
            while($row = $result->fetch_assoc()) {
                $row['avatar'] = $row['avatar'] ?: ($row['type'] === 'user' ? 'assets/images/default-profile.png' : 'assets/images/default-group.png');
                $row['id'] = ($row['type'] === 'user' ? 'u_' : 'g_') . $row['id'];
                $chats[] = $row;
            }
            echo json_encode(['success' => true, 'chats' => $chats]);
            exit();

        case 'forward_message':
            $message_id = (int)($_POST['message_id'] ?? 0);
            $chat_id_param = $_POST['chat_id'] ?? '';
            $is_group = str_starts_with($chat_id_param, 'g_');
            $target_id = (int)substr($chat_id_param, 2);
            
            // دریافت پیام اصلی
            $stmt = $conn->prepare("
                SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar
                FROM messages m
                JOIN users u ON m.sender_id = u.id
                WHERE m.message_id = ?
            ");
            $stmt->bind_param('i', $message_id);
            $stmt->execute();
            $original_message = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            
            if (!$original_message) {
                echo json_encode(['success' => false, 'error' => 'پیام اصلی یافت نشد']);
                exit();
            }
            
            // ایجاد پیام جدید
            $conn->begin_transaction();
            try {
                $query = "INSERT INTO messages (sender_id, receiver_id, group_id, message_content, message_type, file_path, is_forwarded, original_sender_id) 
                          VALUES (?, ?, ?, ?, ?, ?, 1, ?)";
                $stmt = $conn->prepare($query);
                $receiver_id = !$is_group ? $target_id : null;
                $group_id = $is_group ? $target_id : null;
                $stmt->bind_param(
                    "iiisssi", 
                    $current_user_id, 
                    $receiver_id, 
                    $group_id, 
                    $original_message['message_content'], 
                    $original_message['message_type'], 
                    $original_message['file_path'], 
                    $original_message['sender_id']
                );
                $stmt->execute();
                $new_message_id = $conn->insert_id;
                
                // دریافت اطلاعات پیام جدید برای ارسال از طریق WebSocket
                $msg_stmt = $conn->prepare("
                    SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar,
                           ou.full_name as original_sender_name
                    FROM messages m
                    JOIN users u ON m.sender_id = u.id
                    JOIN users ou ON m.original_sender_id = ou.id
                    WHERE m.message_id = ?
                ");
                $msg_stmt->bind_param('i', $new_message_id);
                $msg_stmt->execute();
                $message_data = $msg_stmt->get_result()->fetch_assoc();
                $message_data['chat_id'] = $chat_id_param;
                $message_data['sender_avatar'] = $message_data['sender_avatar'] ?: 'assets/images/default-profile.png';
                
                // تعیین گیرندگان
                $recipients = [];
                if ($is_group) {
                    $mem_stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
                    $mem_stmt->bind_param('i', $target_id);
                    $mem_stmt->execute();
                    $members = $mem_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $recipients = array_column($members, 'user_id');
                } else {
                    $recipients = [$current_user_id, $target_id];
                }
                
                WebSocketPublisher::publish('new_message', $message_data, $recipients);
                $conn->commit();
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                $conn->rollback();
                error_log("Forward message error: " . $e->getMessage());
                echo json_encode(['success' => false, 'error' => 'خطا در فوروارد پیام']);
            }
            exit();
    }
    exit();
}

// --- Page Rendering Logic ---
$chat_id_param = $_GET['chat_id'] ?? null;
$chat_info = null;
$messages = [];
$is_group = false;
$target_id = 0;

if ($chat_id_param) {
    $is_group = str_starts_with($chat_id_param, 'g_');
    $target_id = (int)substr($chat_id_param, 2);

    if ($is_group) {
        $stmt = $conn->prepare("SELECT g.*, (SELECT COUNT(*) FROM group_members WHERE group_id = g.group_id) as member_count FROM groups g WHERE g.group_id = ?");
        $stmt->bind_param("i", $target_id);
        $stmt->execute();
        $chat_info = $stmt->get_result()->fetch_assoc();
        if ($chat_info) {
            $chat_info['group_avatar'] = $chat_info['group_avatar'] ?: 'assets/images/default-group.png';
        }
    } else {
        $chat_info = getUserData($target_id, $conn); 
        if ($chat_info) {
            $chat_info['online_status'] = getUserOnlineStatus($chat_info);
        }
    }

    if ($chat_info) {
        if ($is_group) {
            $query = "SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar, rm.message_content as reply_content, ru.full_name as reply_sender_name FROM messages m JOIN users u ON m.sender_id = u.id LEFT JOIN messages rm ON m.reply_to_message_id = rm.message_id LEFT JOIN users ru ON rm.sender_id = ru.id WHERE m.group_id = ? AND m.is_deleted = 0 ORDER BY m.timestamp DESC LIMIT 50";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("i", $target_id);
        } else {
            $query = "SELECT m.*, u.full_name as sender_full_name, u.profile_image as sender_avatar, rm.message_content as reply_content, ru.full_name as reply_sender_name FROM messages m JOIN users u ON m.sender_id = u.id LEFT JOIN messages rm ON m.reply_to_message_id = rm.message_id LEFT JOIN users ru ON rm.sender_id = ru.id WHERE ((m.sender_id = ? AND m.receiver_id = ?) OR (m.sender_id = ? AND m.receiver_id = ?)) AND m.is_deleted = 0 ORDER BY m.timestamp DESC LIMIT 50";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("iiii", $current_user_id, $target_id, $target_id, $current_user_id);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        while($row = $result->fetch_assoc()) {
            $row['sender_avatar'] = $row['sender_avatar'] ?: 'assets/images/default-profile.png';
            $messages[] = $row;
        }
        $messages = array_reverse($messages);
    }
}

// --- Load Chat List with Last Message (FIXED QUERY) ---
$chat_list_query = "
    SELECT chat_id, type, name, avatar, last_message_content, last_message_timestamp
    FROM (
        -- User Chats
        SELECT
            CONCAT('u_', u.id) as chat_id,
            'user' as type,
            u.full_name as name,
            u.profile_image as avatar,
            (SELECT m.message_content FROM messages m WHERE ((m.sender_id = u.id AND m.receiver_id = ?) OR (m.receiver_id = u.id AND m.sender_id = ?)) AND m.is_deleted = 0 ORDER BY m.timestamp DESC LIMIT 1) as last_message_content,
            (SELECT m.timestamp FROM messages m WHERE ((m.sender_id = u.id AND m.receiver_id = ?) OR (m.receiver_id = u.id AND m.sender_id = ?)) AND m.is_deleted = 0 ORDER BY m.timestamp DESC LIMIT 1) as last_message_timestamp
        FROM users u
        WHERE u.id != ? AND EXISTS (SELECT 1 FROM messages m WHERE (m.sender_id = u.id AND m.receiver_id = ?) OR (m.receiver_id = u.id AND m.sender_id = ?))

        UNION ALL

        -- Group Chats
        SELECT
            CONCAT('g_', g.group_id) as chat_id,
            'group' as type,
            g.group_name as name,
            g.group_avatar as avatar,
            (SELECT m.message_content FROM messages m WHERE m.group_id = g.group_id AND m.is_deleted = 0 ORDER BY m.timestamp DESC LIMIT 1) as last_message_content,
            (SELECT m.timestamp FROM messages m WHERE m.group_id = g.group_id AND m.is_deleted = 0 ORDER BY m.timestamp DESC LIMIT 1) as last_message_timestamp
        FROM groups g
        JOIN group_members gm ON g.group_id = gm.group_id
        WHERE gm.user_id = ?
    ) as chats
    WHERE last_message_timestamp IS NOT NULL
    ORDER BY last_message_timestamp DESC;
";

$chat_list_stmt = $conn->prepare($chat_list_query);
$chat_list_stmt->bind_param('iiiiiiii', $current_user_id, $current_user_id, $current_user_id, $current_user_id, $current_user_id, $current_user_id, $current_user_id, $current_user_id);
$chat_list_stmt->execute();
$chat_list_result = $chat_list_stmt->get_result();
$chat_list = [];
while($row = $chat_list_result->fetch_assoc()) {
     $is_user = $row['type'] === 'user';
     $chat_list[] = [
        'id' => $row['chat_id'],
        'name' => $row['name'],
        'avatar' => $row['avatar'] ?: ($is_user ? 'assets/images/default-profile.png' : 'assets/images/default-group.png'),
        'last_message' => $row['last_message_content'] ? mb_substr($row['last_message_content'], 0, 25) . '...' : 'فایل',
        'is_active' => $chat_id_param == $row['chat_id']
    ];
}
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>پیام‌رسان</title>
    <link rel="stylesheet" href="assets/css/messages.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>
<body>
    <div class="telegram-web-container">
        <!-- Sidebar -->
        <aside class="sidebar">
            <div class="sidebar-header">
                <button id="create-chat-btn" class="sidebar-action-btn" title="ایجاد چت جدید"><i class="fa fa-plus"></i></button>
                <button id="create-group-btn" class="sidebar-action-btn" title="ایجاد گروه جدید"><i class="fa fa-users"></i></button>
                <input type="search" id="sidebar-search-input" placeholder="جستجو...">
                <a href="profile.php" class="sidebar-action-btn" title="بازگشت به پروفایل"><i class="fa fa-user"></i></a>
            </div>
            <div class="chat-list" id="chat-list-container">
                <?php if (empty($chat_list)): ?>
                    <p class="no-chats">چتی برای نمایش وجود ندارد.</p>
                <?php else: ?>
                    <?php foreach ($chat_list as $chat): ?>
                        <?= MessageTemplate::renderChatItem($chat, $chat['is_active']) ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </aside>

        <!-- Chat Area -->
        <main class="chat-area">
            <?php if ($chat_info): ?>
                <div class="chat-header">
                    <button class="mobile-menu-toggle" id="mobile-menu-toggle" title="منو"><i class="fa fa-bars"></i></button>
                    <img id="chat-header-avatar" src="<?= htmlspecialchars($is_group ? $chat_info['group_avatar'] : ($chat_info['profile_image'] ?? '')) ?>" alt="avatar" class="avatar">
                    <div class="chat-details">
                        <div class="chat-title"><?= htmlspecialchars($is_group ? $chat_info['group_name'] : ($chat_info['full_name'] ?? '')) ?></div>
                        <div class="chat-status" id="chat-status" data-original-status="<?= htmlspecialchars($is_group ? $chat_info['member_count'] . ' عضو' : ($chat_info['online_status'] ?? '')) ?>">
                           <?= htmlspecialchars($is_group ? $chat_info['member_count'] . ' عضو' : ($chat_info['online_status'] ?? '')) ?>
                        </div>
                    </div>
                    <div class="chat-actions">
                        <button id="search-in-chat-btn" class="action-btn" title="جستجو در چت"><i class="fa fa-search"></i></button>
                        <button id="chat-info-btn" class="action-btn" title="اطلاعات"><i class="fa fa-ellipsis-v"></i></button>
                    </div>
                </div>

                <div class="message-list" id="message-list">
                    <?php 
                    $currentDate = '';
                    foreach ($messages as $msg): 
                        $messageDate = date('Y-m-d', strtotime($msg['timestamp']));
                        if ($messageDate !== $currentDate) {
                            echo MessageTemplate::renderDateSeparator($messageDate);
                            $currentDate = $messageDate;
                        }
                        echo MessageTemplate::renderMessage($msg, $current_user_id, $is_group);
                    endforeach; 
                    ?>
                </div>

                <div class="message-input-wrapper">
                    <div id="reply-preview-banner" class="reply-preview-banner" style="display: none;">
                        <div class="reply-banner-content">
                            <div class="reply-banner-title">پاسخ به</div>
                            <div id="reply-banner-text" class="reply-banner-text"></div>
                        </div>
                        <button id="close-reply-banner" class="close-reply-banner">&times;</button>
                    </div>
                    <form id="message-form" class="message-form">
                        <button type="button" class="input-action-btn" id="emoji-btn" title="اموجی"><i class="fa fa-smile"></i></button>
                        <button type="button" class="input-action-btn" id="attach-file-btn" title="ضمیمه فایل"><i class="fa fa-paperclip"></i></button>
                        <input type="file" id="file-input" style="display:none;">
                        <textarea id="message-input" placeholder="پیام بنویسید..." rows="1"></textarea>
                        <button type="button" class="input-action-btn" id="record-btn" title="ضبط صدا"><i class="fa fa-microphone"></i></button>
                        <button type="submit" class="send-button" id="send-btn"><i class="fa fa-paper-plane"></i></button>
                    </form>
                </div>
            <?php else: ?>
                <div class="no-chat-selected">
                    <i class="fa fa-comments fa-5x"></i>
                    <p>یک گفت‌وگو را برای شروع انتخاب کنید</p>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <!-- Include Modals -->
    <?php include __DIR__ . '/includes/modals.php'; ?>
    
    <script>
        const CURRENT_USER_ID = <?= $current_user_id ?>;
        const ACTIVE_CHAT_ID = '<?= $chat_id_param ?? "" ?>';
        const WS_URL = '<?= WS_URL ?>';
    </script>
    <script src="assets/js/ws-client.js"></script>
    <script src="assets/js/app.js"></script>
</body>
</html>