<?php
// ws-publisher.php

class WebSocketPublisher {
    /**
     * یک رویداد را از طریق سرور HTTP به سرور WebSocket ارسال می‌کند.
     *
     * @param string $event نام رویداد (مثلاً 'new_message')
     * @param array $data داده‌های مربوط به رویداد
     * @param array $recipients آرایه‌ای از شناسه‌های کاربرانی که باید پیام را دریافت کنند
     * @return bool
     */
    public static function publish(string $event, array $data, array $recipients): bool {
        $payload = json_encode([
            'secret'     => WS_PUBLISH_SECRET,
            'event'      => $event,
            'data'       => $data,
            'recipients' => $recipients
        ]);

        $context = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => "Content-Type: application/json\r\n" .
                             "Content-Length: " . strlen($payload) . "\r\n",
                'content' => $payload,
                'timeout' => 5, // 5 ثانیه
            ]
        ]);

        $result = @file_get_contents(WS_PUBLISH_URL . '/publish', false, $context);
        
        if ($result === false) {
            error_log("WebSocketPublisher: Failed to connect to " . WS_PUBLISH_URL);
            return false;
        }

        // بررسی کد وضعیت HTTP از هدرهای پاسخ
        if (isset($http_response_header)) {
            preg_match('{HTTP\/\S*\s(\d{3})}', $http_response_header[0], $match);
            if (isset($match[1]) && $match[1] == '200') {
                return true;
            }
            error_log("WebSocketPublisher: Received non-200 response: " . $http_response_header[0]);
        }

        return false;
    }
}
?>
