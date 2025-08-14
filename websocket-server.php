<?php
require __DIR__ . '/vendor/autoload.php';

use Ratchet\MessageComponentInterface;
use Ratchet\ConnectionInterface;
use Ratchet\Server\IoServer;
use Ratchet\Http\HttpServer;
use Ratchet\WebSocket\WsServer;
use React\EventLoop\Loop;
use React\Socket\SocketServer;
use React\Http\HttpServer as ReactHttpServer;
use React\Http\Message\Response;
use Psr\Http\Message\ServerRequestInterface;

// بارگذاری تنظیمات
require __DIR__ . '/includes/config.php';
$conn = Database::getInstance()->getConnection();


class ChatServer implements MessageComponentInterface {
    protected SplObjectStorage $clients;
    protected array $userConnections = []; // [userId => conn]
    protected array $connectionUsers = []; // [resourceId => userId]

    public function __construct() {
        $this->clients = new SplObjectStorage();
        echo "WebSocket server started on " . WS_URL . "\n";
    }

    public function onOpen(ConnectionInterface $conn) {
        $this->clients->attach($conn);
        echo "New connection! ({$conn->resourceId})\n";
    }

    public function onMessage(ConnectionInterface $from, $msg) {
        $data = json_decode($msg, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            echo "Invalid JSON received from {$from->resourceId}\n";
            return;
        }

        switch ($data['type'] ?? '') {
            case 'auth':
                $this->handleAuth($from, $data);
                break;
            
            case 'typing':
                $this->handleTyping($from, $data);
                break;
        }
    }

    public function onClose(ConnectionInterface $conn) {
        $this->clients->detach($conn);
        if (isset($this->connectionUsers[$conn->resourceId])) {
            $userId = $this->connectionUsers[$conn->resourceId];
            unset($this->userConnections[$userId]);
            unset($this->connectionUsers[$conn->resourceId]);

            // بروزرسانی وضعیت is_online در دیتابیس
            $this->updateUserOnlineStatus($userId, false);
            
            // اطلاع به دیگران که کاربر آفلاین شد
            $this->broadcastUserStatusChange($userId, false);

            echo "User {$userId} ({$conn->resourceId}) disconnected.\n";
        } else {
            echo "Connection {$conn->resourceId} has disconnected.\n";
        }
    }

    public function onError(ConnectionInterface $conn, \Exception $e) {
        echo "An error has occurred: {$e->getMessage()}\n";
        $conn->close();
    }

    private function handleAuth(ConnectionInterface $conn, array $data) {
        $userId = (int)($data['user_id'] ?? 0);
        if ($userId > 0) {
            $this->userConnections[$userId] = $conn;
            $this->connectionUsers[$conn->resourceId] = $userId;
            
            // بروزرسانی وضعیت is_online در دیتابیس
            $this->updateUserOnlineStatus($userId, true);

            // اطلاع به دیگران که کاربر آنلاین شد
            $this->broadcastUserStatusChange($userId, true);

            echo "User {$userId} authenticated for connection {$conn->resourceId}\n";
        }
    }

    private function handleTyping(ConnectionInterface $from, array $data) {
        global $conn;
        $userId = $this->connectionUsers[$from->resourceId] ?? 0;
        $chatId = $data['chat_id'] ?? null;
        $isTyping = $data['is_typing'] ?? false;

        if (!$userId || !$chatId) return;

        $userData = $this->getUserData($userId, $conn);
        if (!$userData) return;

        $eventData = [
            'user_id' => $userId,
            'user_name' => $userData['full_name'],
            'chat_id' => $chatId,
            'clear' => !$isTyping
        ];

        $this->broadcastToChat($chatId, 'user_typing', $eventData, [$userId]);
    }
    
    private function getUserData(int $userId, mysqli $conn): ?array {
        $stmt = $conn->prepare("SELECT id, username, full_name, profile_image FROM users WHERE id = ?");
        $stmt->bind_param("i", $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc();
    }
    
    private function updateUserOnlineStatus(int $userId, bool $isOnline) {
        global $conn;
        $lastSeen = $isOnline ? null : date('Y-m-d H:i:s');
        $stmt = $conn->prepare("UPDATE users SET is_online = ?, last_seen = ? WHERE id = ?");
        $isOnlineInt = (int)$isOnline;
        $stmt->bind_param('isi', $isOnlineInt, $lastSeen, $userId);
        $stmt->execute();
        $stmt->close();
    }

    private function broadcastUserStatusChange(int $userId, bool $isOnline) {
        global $conn;
        
        if (!$isOnline) {
            // Get last_seen timestamp for offline status
            $stmt = $conn->prepare("SELECT last_seen FROM users WHERE id = ?");
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            $userData = $result->fetch_assoc();
            $stmt->close();
            
            $lastSeen = $userData['last_seen'] ?? date('Y-m-d H:i:s');
        } else {
            $lastSeen = null;
        }
        
        $eventData = [
            'user_id' => $userId,
            'is_online' => $isOnline,
            'last_seen' => $lastSeen
        ];
        
        // Broadcast to all connected users
        $this->broadcastEvent('user_status_change', $eventData);
    }

    public function broadcastToChat(string $chatId, string $event, array $data, array $excludeUserIds = []) {
        global $conn;
        $recipients = [];

        if (str_starts_with($chatId, 'g_')) {
            $groupId = (int)substr($chatId, 2);
            $stmt = $conn->prepare("SELECT user_id FROM group_members WHERE group_id = ?");
            $stmt->bind_param('i', $groupId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $recipients[] = $row['user_id'];
            }
            $stmt->close();
        } else if (str_starts_with($chatId, 'u_')) {
            $targetId = (int)substr($chatId, 2);
            $senderId = $this->connectionUsers[array_search($chatId, array_column($this->userConnections, 'resourceId'))] ?? $data['user_id'] ?? 0;
            $recipients = [$senderId, $targetId];
        }

        $filteredRecipients = array_diff($recipients, $excludeUserIds);
        $this->broadcastToUsers($filteredRecipients, $event, $data);
    }
    
    public function broadcastToUsers(array $userIds, string $event, array $data) {
        $payload = json_encode(['event' => $event, 'data' => $data]);
        foreach ($userIds as $userId) {
            if (isset($this->userConnections[$userId])) {
                $this->userConnections[$userId]->send($payload);
            }
        }
    }

    public function broadcastEvent(string $event, array $data) {
        $payload = json_encode(['event' => $event, 'data' => $data]);
        foreach ($this->clients as $client) {
            $client->send($payload);
        }
    }
}

// --- HTTP Publisher Server ---
$chatServerInstance = new ChatServer();

$httpPublisher = new ReactHttpServer(function (ServerRequestInterface $request) use ($chatServerInstance) {
    if ($request->getUri()->getPath() !== '/publish' || $request->getMethod() !== 'POST') {
        return new Response(404, ['Content-Type' => 'text/plain'], 'Not Found');
    }

    $body = json_decode((string)$request->getBody(), true);
    if (json_last_error() !== JSON_ERROR_NONE || !isset($body['secret'], $body['event'], $body['data'], $body['recipients'])) {
        return new Response(400, ['Content-Type' => 'text/plain'], 'Bad Request');
    }

    if ($body['secret'] !== WS_PUBLISH_SECRET) {
        return new Response(401, ['Content-Type' => 'text/plain'], 'Unauthorized');
    }

    $chatServerInstance->broadcastToUsers($body['recipients'], $body['event'], $body['data']);

    return new Response(200, ['Content-Type' => 'text/plain'], 'Published');
});

// --- Start Servers ---
$loop = Loop::get();

// WebSocket Server on port 8080
$wsSocket = new SocketServer(str_replace('ws://', '0.0.0.0:', WS_URL), [], $loop);
$wsServer = new IoServer(new HttpServer(new WsServer($chatServerInstance)), $wsSocket, $loop);

// HTTP Publisher Server on port 8081
$httpSocket = new SocketServer(str_replace('http://', '0.0.0.0:', WS_PUBLISH_URL), [], $loop);
$httpPublisher->listen($httpSocket);

echo "HTTP Publisher is running on " . WS_PUBLISH_URL . "\n";
$loop->run();
