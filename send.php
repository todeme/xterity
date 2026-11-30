<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out(int $code, bool $ok): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok]);
    exit;
}

function clean($v, int $max): string {
    $v = is_string($v) ? $v : '';
    $v = trim(strip_tags($v));
    $v = preg_replace('/\s+/u', ' ', $v) ?? '';
    return mb_substr($v, 0, $max);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, false);

$config = require __DIR__ . '/config.php';
$token  = (string)($config['bot_token'] ?? '');
// chat_id можно указать один или несколько через запятую: '111,222'
$chatIds = array_values(array_filter(array_map('trim', explode(',', (string)($config['chat_id'] ?? '')))));
if ($token === '' || !$chatIds || strpos($token, 'ВСТАВЬТЕ') !== false) {
    error_log('send.php: bot_token/chat_id не настроены в config.php');
    out(500, false);
}

// Форма шлёт multipart/form-data: текстовые поля + до 5 фото (уже уменьшенных в браузере).
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 30 * 1024 * 1024) out(413, false);
$d = $_POST;
if (!$d) out(400, false);

// Ловушка для ботов: настоящий человек это поле не заполняет.
if (!empty($d['website'])) out(200, true);

// Не чаще одной заявки в 20 секунд с одного IP.
$ip   = $_SERVER['REMOTE_ADDR'] ?? 'x';
$lock = sys_get_temp_dir() . '/xt_form_' . md5($ip);
if (is_file($lock) && (time() - (int)filemtime($lock)) < 20) out(429, false);

$name  = clean($d['name'] ?? '', 60);
$phone = clean($d['phone'] ?? '', 25);
$svc   = clean($d['service'] ?? '', 60);
$car   = clean($d['car'] ?? '', 80);
$reply = ['tg' => 'Telegram', 'wa' => 'WhatsApp', 'call' => 'Звонок'][is_string($d['reply'] ?? null) ? $d['reply'] : ''] ?? '—';

if (mb_strlen($name) < 2 || strlen(preg_replace('/\D/', '', $phone) ?? '') !== 11) out(422, false);

// Фото: только настоящие JPEG/PNG/WebP, не больше 5 штук и 8 МБ каждое.
$photos = [];
$f = $_FILES['photos'] ?? null;
if (is_array($f) && is_array($f['tmp_name'] ?? null)) {
    foreach ($f['tmp_name'] as $i => $tmp) {
        if (count($photos) >= 5) break;
        if (($f['error'][$i] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($tmp) || ($f['size'][$i] ?? 0) > 8 * 1024 * 1024) continue;
        $info = @getimagesize($tmp);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) continue;
        $photos[] = ['path' => $tmp, 'mime' => $info['mime']];
    }
}

$when = (new DateTime('now', new DateTimeZone('Europe/Moscow')))->format('d.m.Y H:i');
$text = "🔔 Новая заявка с сайта\n\n"
      . "Имя: $name\n"
      . "Телефон: $phone\n"
      . "Услуга: " . ($svc ?: '—') . "\n"
      . "Авто: " . ($car ?: '—') . "\n"
      . "Ответить в: $reply\n"
      . "Фото: " . ($photos ? count($photos) . ' шт.' : 'нет') . "\n"
      . "Время (МСК): $when";

$url = "https://api.telegram.org/bot{$token}/sendMessage";

function tg_send(string $url, string $chatId, string $text): bool {
    $body = http_build_query(['chat_id' => $chatId, 'text' => $text]);
    $resp = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $resp = curl_exec($ch);
        curl_close($ch);
    } else {
        $resp = @file_get_contents($url, false, stream_context_create(['http' => [
            'method'  => 'POST',
            'header'  => 'Content-Type: application/x-www-form-urlencoded',
            'content' => $body,
            'timeout' => 10,
        ]]));
    }
    $j = is_string($resp) ? json_decode($resp, true) : null;
    if (!is_array($j) || empty($j['ok'])) {
        error_log("send.php: Telegram ошибка для чата {$chatId}: " . (is_string($resp) ? $resp : 'нет ответа'));
        return false;
    }
    return true;
}

// Фото в Telegram: одно — sendPhoto, несколько — альбомом sendMediaGroup. Нужен curl.
function tg_photos(string $token, string $chatId, array $photos): bool {
    if (!$photos) return true;
    if (!function_exists('curl_init')) { error_log('send.php: нет curl, фото не отправлены'); return false; }
    $fields = ['chat_id' => $chatId];
    if (count($photos) === 1) {
        $method = 'sendPhoto';
        $fields['photo'] = new CURLFile($photos[0]['path'], $photos[0]['mime'], 'photo.jpg');
    } else {
        $method = 'sendMediaGroup';
        $media = [];
        foreach ($photos as $i => $p) {
            $media[] = ['type' => 'photo', 'media' => "attach://p$i"];
            $fields["p$i"] = new CURLFile($p['path'], $p['mime'], "photo$i.jpg");
        }
        $fields['media'] = json_encode($media);
    }
    $ch = curl_init("https://api.telegram.org/bot{$token}/{$method}");
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $fields,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 30,
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $j = is_string($resp) ? json_decode($resp, true) : null;
    if (!is_array($j) || empty($j['ok'])) {
        error_log("send.php: фото в Telegram не ушли для чата {$chatId}: " . (is_string($resp) ? $resp : 'нет ответа'));
        return false;
    }
    return true;
}

// Письмо на почту. Адрес по умолчанию можно переопределить в config.php ключом 'mail_to'.
function mail_send(string $to, string $text): bool {
    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?? 'localhost');
    $host = preg_replace('/^www\./', '', $host) ?? 'localhost';
    $host = preg_replace('/[^a-z0-9.\-]/', '', $host) ?: 'localhost';
    $from = 'no-reply@' . $host;
    $subject = '=?UTF-8?B?' . base64_encode('Новая заявка с сайта Xterity Studio') . '?=';
    $headers = "From: {$from}\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: 8bit";
    $ok = @mail($to, $subject, $text, $headers, '-f' . $from);
    if (!$ok) error_log('send.php: не удалось отправить письмо на ' . $to);
    return (bool)$ok;
}

$mailTo = trim((string)($config['mail_to'] ?? 'xterity.studio@yandex.ru'));

// Заявка считается принятой, если дошла хотя бы одним способом: в Telegram или на почту.
$delivered = false;
foreach ($chatIds as $cid) {
    if (tg_send($url, $cid, $text)) { $delivered = true; tg_photos($token, $cid, $photos); }
}
if ($mailTo !== '' && filter_var($mailTo, FILTER_VALIDATE_EMAIL)) {
    if (mail_send($mailTo, $text)) $delivered = true;
}
if (!$delivered) out(502, false);

@touch($lock);
out(200, true);
