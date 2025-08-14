<?php
/**
 * Message Template Functions
 * Provides reusable message rendering functions for the messaging system
 */

class MessageTemplate {
    
    /**
     * Render a single message with all its components
     */
    public static function renderMessage($message, $currentUserId, $isGroup = false) {
        $isOwn = $message['sender_id'] == $currentUserId;
        $time = date('H:i', strtotime($message['timestamp']));
        
        // Main container classes
        $containerClasses = ['message-container'];
        if ($isOwn) $containerClasses[] = 'own';
        if ($isGroup) $containerClasses[] = 'group-message';
        
        // Sender avatar for group messages
        $senderAvatarHTML = '';
        if (!$isOwn && $isGroup) {
            $avatar = $message['sender_avatar'] ?: 'assets/images/default-profile.png';
            $senderAvatarHTML = '<img src="' . htmlspecialchars($avatar) . '" class="message-sender-avatar" alt="sender">';
        }
        
        // Sender name for group messages
        $senderNameHTML = '';
        if (!$isOwn && $isGroup) {
            $senderNameHTML = '<div class="sender-name">' . htmlspecialchars($message['sender_full_name']) . '</div>';
        }
        
        // Reply preview
        $replyHTML = '';
        if (isset($message['reply_to_message_id']) && $message['reply_to_message_id']) {
            $replyHTML = '<div class="reply-preview">
                <div class="reply-sender">' . htmlspecialchars($message['reply_sender_name'] ?? 'کاربر') . '</div>
                <div class="reply-content">' . htmlspecialchars($message['reply_content'] ?? '...') . '</div>
            </div>';
        }
        
        // Message content (text, image, audio, file)
        $messageContentHTML = self::renderMessageContent($message);
        
        // Message meta
        $metaHTML = self::renderMessageMeta($message, $isOwn, $time);
        
        return '<div class="' . implode(' ', $containerClasses) . '" id="message-' . $message['message_id'] . '" data-message-id="' . $message['message_id'] . '">
            ' . $senderAvatarHTML . '
            <div class="message-bubble" data-content="' . htmlspecialchars($message['message_content'] ?? '') . '">
                ' . $senderNameHTML . '
                ' . $replyHTML . '
                <div class="message-content">' . $messageContentHTML . '</div>
                ' . $metaHTML . '
            </div>
        </div>';
    }
    
    /**
     * Render message content based on type
     */
    private static function renderMessageContent($message) {
        $content = '';
        
        // Handle different message types
        if ($message['message_type'] === 'image' && !empty($message['file_path'])) {
            $content .= '<img src="' . htmlspecialchars($message['file_path']) . '" alt="تصویر" class="message-image" loading="lazy">';
        } elseif ($message['message_type'] === 'audio' && !empty($message['file_path'])) {
            $content .= '<audio controls src="' . htmlspecialchars($message['file_path']) . '"></audio>';
        } elseif ($message['message_type'] === 'file' && !empty($message['file_path'])) {
            $fileName = basename($message['file_path']);
            $content .= '<a href="' . htmlspecialchars($message['file_path']) . '" target="_blank" class="message-file">
                <i class="fa fa-file"></i>
                <span>' . htmlspecialchars($fileName) . '</span>
            </a>';
        }
        
        // Add text content if exists
        if (!empty($message['message_content'])) {
            $content .= nl2br(htmlspecialchars($message['message_content']));
        }
        
        return $content;
    }
    
    /**
     * Render message metadata
     */
    private static function renderMessageMeta($message, $isOwn, $time) {
        $meta = '<div class="message-meta">';
        
        if (isset($message['is_edited']) && $message['is_edited']) {
            $meta .= '<span class="edited-label">ویرایش شده</span>';
        }
        
        $meta .= '<span class="message-time">' . $time . '</span>';
        
        if ($isOwn) {
            $readStatus = isset($message['is_read']) && $message['is_read'] ? 'fa-check-double read' : 'fa-check';
            $meta .= '<span class="read-status"><i class="fa ' . $readStatus . '"></i></span>';
        }
        
        $meta .= '</div>';
        return $meta;
    }
    
    /**
     * Render chat list item
     */
    public static function renderChatItem($chat, $isActive = false) {
        $activeClass = $isActive ? 'active' : '';
        $avatar = $chat['avatar'] ?: 'assets/images/default-profile.png';
        
        return '<a href="?chat_id=' . htmlspecialchars($chat['id']) . '" class="chat-item ' . $activeClass . '" data-chat-id="' . htmlspecialchars($chat['id']) . '">
            <img src="' . htmlspecialchars($avatar) . '" alt="avatar" class="chat-avatar">
            <div class="chat-info">
                <div class="chat-name">' . htmlspecialchars($chat['name']) . '</div>
                <div class="chat-preview">' . htmlspecialchars($chat['last_message']) . '</div>
            </div>
        </a>';
    }
    
    /**
     * Render typing indicator
     */
    public static function renderTypingIndicator($userName) {
        return '<div class="typing-indicator">
            <div class="typing-dots">
                <span></span>
                <span></span>
                <span></span>
            </div>
            <span class="typing-text">' . htmlspecialchars($userName) . ' در حال تایپ است...</span>
        </div>';
    }
    
    /**
     * Render search result with highlighted text
     */
    public static function renderSearchResult($message, $searchTerm, $currentUserId, $isGroup = false) {
        $highlightedContent = preg_replace(
            '/(' . preg_quote($searchTerm, '/') . ')/i',
            '<mark>$1</mark>',
            htmlspecialchars($message['message_content'] ?? '')
        );
        
        $message['message_content'] = $highlightedContent;
        return self::renderMessage($message, $currentUserId, $isGroup);
    }
    
    /**
     * Render date separator
     */
    public static function renderDateSeparator($date) {
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        
        if ($date == $today) {
            $displayDate = 'امروز';
        } elseif ($date == $yesterday) {
            $displayDate = 'دیروز';
        } else {
            $displayDate = date('j F Y', strtotime($date));
        }
        
        return '<div class="date-separator">
            <span class="date-line"></span>
            <span class="date-text">' . $displayDate . '</span>
            <span class="date-line"></span>
        </div>';
    }
}
?>
