<?php


const BOT_TOKEN = '8064307338:AAEqAhhw25NZ3J_GwF8D2oL186INVvDxOVQ'; 
const API_BASE  = 'https://api.telegram.org/bot' . BOT_TOKEN . '/';

$dataDir    = __DIR__ . '/data';
$filesDir   = $dataDir . '/files';
$statesFile = $dataDir . '/states.json';


if (!extension_loaded('gd')) { echo "GD не загружен. Включи extension=gd в php.ini\n"; exit(1); }
$gi = gd_info();
if (empty($gi['JPEG Support']) || empty($gi['PNG Support'])) { echo "GD без JPEG/PNG. Проверь extension_dir и PATH.\n"; exit(1); }

// ImageMagick для TIFF
function magickAvailable(): bool {
    $out = @shell_exec('magick -version 2>NUL');
    return is_string($out) && stripos($out, 'ImageMagick') !== false;
}
function pngToTiffWithMagick(string $pngPath, string $tiffPath): bool {
    $cmd = 'magick ' . escapeshellarg($pngPath) . ' ' . escapeshellarg($tiffPath);
    $ret = null; @exec($cmd, $o, $ret);
    return $ret === 0 && file_exists($tiffPath);
}
function supportsTiff(): bool { return magickAvailable(); }

//
if (!file_exists($dataDir))  mkdir($dataDir, 0755, true);
if (!file_exists($filesDir)) mkdir($filesDir, 0755, true);
if (!file_exists($statesFile)) file_put_contents($statesFile, json_encode(new stdClass()));

function apiRequest($method, $params = []) {
    $url = API_BASE . $method;
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

    $hasFile = false;
    foreach ($params as $v) if ($v instanceof CURLFile) { $hasFile = true; break; }

    if ($hasFile) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $params);
    } else {
        if (!empty($params)) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($params));
        }
    }

    $res = curl_exec($ch);
    if ($res === false) { error_log('Curl error: ' . curl_error($ch)); curl_close($ch); return null; }
    curl_close($ch);
    return json_decode($res, true);
}

function sendMessage($chat_id, $text, $reply_markup = null) {
    $p = ['chat_id'=>$chat_id, 'text'=>$text, 'parse_mode'=>'HTML'];
    if ($reply_markup) $p['reply_markup'] = json_encode($reply_markup);
    return apiRequest('sendMessage', $p);
}
function answerCallbackQuery($id, $text=null) {
    $p = ['callback_query_id'=>$id];
    if ($text!==null) $p['text']=$text;
    return apiRequest('answerCallbackQuery', $p);
}
function sendDocumentFile($chat_id, $file_path, $caption=null) {
    if (!file_exists($file_path)) return null;
    $p=['chat_id'=>$chat_id,'document'=>new CURLFile($file_path)];
    if ($caption) $p['caption']=$caption;
    return apiRequest('sendDocument', $p);
}
function getFileById($file_id) { return apiRequest('getFile', ['file_id'=>$file_id]); }
function downloadFile($tgPath, $saveAs) {
    $url = 'https://api.telegram.org/file/bot' . BOT_TOKEN . '/' . $tgPath;
    $data = @file_get_contents($url);
    if ($data===false) return false;
    file_put_contents($saveAs, $data);
    return true;
}
function loadStates(){ global $statesFile; $j=@file_get_contents($statesFile); $a=json_decode($j,true); return is_array($a)?$a:[]; }
function saveStates($a){ global $statesFile; file_put_contents($statesFile, json_encode($a, JSON_PRETTY_PRINT)); }


function fixOrientationIfJpeg(&$img, $path) {
    if (!function_exists('exif_read_data')) return;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($ext !== 'jpg' && $ext !== 'jpeg') return;
    $exif = @exif_read_data($path);
    if (!$exif || empty($exif['Orientation'])) return;
    $o = (int)$exif['Orientation'];
    switch ($o) {
        case 3: $img = imagerotate($img, 180, 0); break;
        case 6: $img = imagerotate($img, -90, 0); break;
        case 8: $img = imagerotate($img, 90, 0); break;
    }
}
function safeExtFromMime(?string $mime, string $fallback='jpg'): string {
    $map = [
        'image/jpeg'=>'jpg','image/jpg'=>'jpg','image/pjpeg'=>'jpg',
        'image/png'=>'png','image/gif'=>'gif',
        'image/tiff'=>'tiff','image/tif'=>'tiff','image/webp'=>'webp'
    ];
    return $mime && isset($map[strtolower($mime)]) ? $map[strtolower($mime)] : $fallback;
}

// GD + TIFF через magick
function processImage($inputPath, $outputPath, $options = []) {
    if (!function_exists('imagecreatefromstring')) return false;

    $blob = @file_get_contents($inputPath);
    if ($blob===false) return false;

    $src = @imagecreatefromstring($blob);
    if ($src===false) return false;

    
    fixOrientationIfJpeg($src, $inputPath);

    $srcW = imagesx($src); $srcH = imagesy($src);
    $work = $src;

    
    if (!empty($options['crop'])) {
        [$tW, $tH] = array_map('intval', explode('x', strtolower($options['crop'])));
        $scale = max($tW / $srcW, $tH / $srcH);
        $newW = (int)ceil($srcW * $scale);
        $newH = (int)ceil($srcH * $scale);

        $tmp = imagecreatetruecolor($newW, $newH);
        imagecopyresampled($tmp, $src, 0,0, 0,0, $newW,$newH, $srcW,$srcH);
        $x = (int)(($newW - $tW)/2); $y = (int)(($newH - $tH)/2);
        $dst = imagecreatetruecolor($tW, $tH);
        imagecopy($dst, $tmp, 0,0, $x,$y, $tW,$tH);
        imagedestroy($tmp);
        $work = $dst;
    }

    
    if (!empty($options['grayscale'])) imagefilter($work, IMG_FILTER_GRAYSCALE);

    
    $fmt = strtolower($options['format'] ?? pathinfo($outputPath, PATHINFO_EXTENSION) ?: 'png');
    if ($fmt === 'jpg') $fmt = 'jpeg';

    
    if ($fmt === 'tiff') {
        if (!magickAvailable()) { if ($work!==$src) imagedestroy($work); imagedestroy($src); return false; }
        $tmpPng = $outputPath . '.tmp.png';
        $okPng  = imagepng($work, $tmpPng);
        if ($work!==$src) imagedestroy($work); imagedestroy($src);
        if (!$okPng) { @unlink($tmpPng); return false; }
        $okTiff = pngToTiffWithMagick($tmpPng, $outputPath);
        @unlink($tmpPng);
        return $okTiff;
    }

    
    $ok = false;
    if ($fmt === 'jpeg') $ok = imagejpeg($work, $outputPath, 90);
    elseif ($fmt === 'png') $ok = imagepng($work, $outputPath);
    elseif ($fmt === 'gif') $ok = imagegif($work, $outputPath);
    else $ok = false;

    if ($work!==$src) imagedestroy($work);
    imagedestroy($src);
    return $ok;
}

// Логика бота
function processUpdate($u) {
    if (isset($u['message'])) handleMessage($u['message']);
    elseif (isset($u['callback_query'])) handleCallbackQuery($u['callback_query']);
}

function handleMessage($m) {
    global $filesDir;
    $chat_id = $m['chat']['id'];

    // /start
    if (!empty($m['text']) && trim($m['text']) === '/start') {
        $text = "Привет! Отправь фото (лучше «как файл», чтобы без сжатия) — я могу:\n• Обрезать/увеличить до стандарта\n• Преобразовать в Ч/Б\n• Конвертировать в PNG/JPG/TIFF";
        $kb = ['inline_keyboard'=>[[['text'=>'Помощь','callback_data'=>'action:help']]]];
        sendMessage($chat_id, $text, $kb);
        return;
    }

    // Фото 
    if (!empty($m['photo'])) {
        $ph = end($m['photo']);
        $file_id = $ph['file_id'];
        $info = getFileById($file_id);
        if (empty($info['result']['file_path'])) { sendMessage($chat_id,'Не удалось получить файл.'); return; }
        $path = $info['result']['file_path'];
        $ext  = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';
        $local= $filesDir . '/' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (!downloadFile($path, $local)) { sendMessage($chat_id,'Ошибка загрузки файла.'); return; }

        $st = loadStates(); $st[$chat_id] = ['orig_file'=>$local,'last_file'=>$local]; saveStates($st);
        sendActionsMenu($chat_id);
        return;
    }

    // Документ — берём только если это image/*
    if (!empty($m['document']) && !empty($m['document']['file_id'])) {
        $mime = strtolower($m['document']['mime_type'] ?? '');
        if (strpos($mime, 'image/') === 0) {
            $file_id = $m['document']['file_id'];
            $info = getFileById($file_id);
            if (empty($info['result']['file_path'])) { sendMessage($chat_id,'Не удалось получить файл.'); return; }
            $path = $info['result']['file_path'];
            $nameExt = pathinfo($m['document']['file_name'] ?? '', PATHINFO_EXTENSION);
            $ext = $nameExt ?: safeExtFromMime($mime, 'jpg');
            $local= $filesDir . '/' . time() . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
            if (!downloadFile($path, $local)) { sendMessage($chat_id,'Ошибка загрузки файла.'); return; }

            $st = loadStates(); $st[$chat_id] = ['orig_file'=>$local,'last_file'=>$local]; saveStates($st);
            sendActionsMenu($chat_id);
            return;
        }
    }

    sendMessage($chat_id, "Отправьте фотографию (или «как файл»). Команда /start — помощь.");
}

function sendActionsMenu($chat_id) {
    $rows1 = [
        ['text'=>'Обрезать/увеличить','callback_data'=>'action:crop'],
        ['text'=>'Ч/Б','callback_data'=>'action:grayscale']
    ];
    $rows2 = [['text'=>'Конвертировать формат','callback_data'=>'action:convert']];
    $rows3 = [['text'=>'Сбросить к оригиналу','callback_data'=>'action:reset']];
    $kb = ['inline_keyboard'=>[$rows1,$rows2,$rows3]];
    sendMessage($chat_id, 'Файл получен. Выберите действие:', $kb);
}

function handleCallbackQuery($cq) {
    $data = $cq['data'] ?? '';
    $chat_id = $cq['message']['chat']['id'];
    $cb_id = $cq['id'];

    $st = loadStates();
    $user = $st[$chat_id] ?? null;

    [$cmd,$arg] = array_pad(explode(':',$data,2), 2, null);

    if ($cmd === 'action') {
        if ($arg === 'crop') {
            $sizes = ['128x128','256x256','512x512','1024x1024'];
            $buttons = array_map(fn($s)=>['text'=>$s,'callback_data'=>'size:'.$s], $sizes);
            $kb = ['inline_keyboard'=>array_chunk($buttons, 2)];
            answerCallbackQuery($cb_id);
            sendMessage($chat_id,'Выберите стандартный размер:', $kb);
            return;
        }
        if ($arg === 'grayscale') {
            if (!$user || empty($user['last_file'])) { answerCallbackQuery($cb_id,'Нет загруженного файла.'); return; }
            answerCallbackQuery($cb_id);
            $in = $user['last_file'];
            $out= preg_replace('/(\.[a-zA-Z0-9]+)$/','_gray$1',$in);
            $ok = processImage($in, $out, ['grayscale'=>true]);
            if (!$ok) { sendMessage($chat_id,'Ошибка обработки.'); return; }
            sendDocumentFile($chat_id, $out, 'Готово — ч/б версия');
            $st[$chat_id]['last_file']=$out; saveStates($st);
            return;
        }
        if ($arg === 'convert') {
            $row1 = [
                ['text'=>'PNG','callback_data'=>'format:png'],
                ['text'=>'JPG','callback_data'=>'format:jpg'],
            ];
            $ik = [$row1];
            if (supportsTiff()) { $ik[] = [ ['text'=>'TIFF','callback_data'=>'format:tiff'] ]; }
            else { $ik[] = [ ['text'=>'TIFF (недоступно)','callback_data'=>'noop:tiff'] ]; }
            answerCallbackQuery($cb_id);
            sendMessage($chat_id,'Выберите формат для конвертации:', ['inline_keyboard'=>$ik]);
            return;
        }
        if ($arg === 'reset') {
            if (!$user || empty($user['orig_file'])) { answerCallbackQuery($cb_id,'Нет исходного файла.'); return; }
            $st[$chat_id]['last_file'] = $user['orig_file']; saveStates($st);
            answerCallbackQuery($cb_id, 'Вернул к оригиналу');
            sendDocumentFile($chat_id, $user['orig_file'], 'Исходный файл восстановлен');
            return;
        }
        if ($arg === 'help') {
            answerCallbackQuery($cb_id);
            sendMessage($chat_id,"Инструкция:\n1) Отправьте фото (или как файл для качества).\n2) Выберите действие.\n3) Можно делать цепочкой (результат → следующее действие). Есть «Сбросить к оригиналу».");
            return;
        }
    }

    if ($cmd === 'size') {
        if (!$user || empty($user['last_file'])) { answerCallbackQuery($cb_id,'Нет загруженного файла.'); return; }
        answerCallbackQuery($cb_id);
        $in = $user['last_file'];
        $size = $arg;
        $out = preg_replace('/(\.[a-zA-Z0-9]+)$/','_'.$size.'$1',$in);
        $ok = processImage($in, $out, ['crop'=>$size]);
        if (!$ok) { sendMessage($chat_id,'Ошибка при кадрировании.'); return; }
        sendDocumentFile($chat_id, $out, "Готово — кадрировано до $size");
        $st[$chat_id]['last_file']=$out; saveStates($st);
        return;
    }

    if ($cmd === 'format') {
        if (!$user || empty($user['last_file'])) { answerCallbackQuery($cb_id,'Нет загруженного файла.'); return; }
        $format = strtolower($arg);
        if ($format === 'tiff' && !supportsTiff()) {
            answerCallbackQuery($cb_id);
            sendMessage($chat_id, "TIFF сейчас недоступен (нет ImageMagick CLI). PNG и JPG работают.");
            return;
        }
        answerCallbackQuery($cb_id);
        $in = $user['last_file'];
        $base = preg_replace('/\.[a-zA-Z0-9]+$/','',$in);
        $out  = $base . '.' . $format;
        $ok = processImage($in, $out, ['format'=>$format]);
        if (!$ok) { sendMessage($chat_id, 'Ошибка конвертации.'); return; }
        sendDocumentFile($chat_id, $out, "Готово — конвертировано в .$format");
        $st[$chat_id]['last_file']=$out; saveStates($st);
        return;
    }

    if ($cmd === 'noop') { answerCallbackQuery($cb_id, 'Формат недоступен в текущей сборке.'); return; }

    answerCallbackQuery($cb_id, 'Неизвестная команда.');
}

// 
$offset = 0;
echo "Bot loop started. Waiting for updates...\n";
while (true) {
    $resp = apiRequest('getUpdates', ['timeout'=>30, 'offset'=>$offset]);
    if ($resp && !empty($resp['result'])) {
        foreach ($resp['result'] as $u) {
            $offset = $u['update_id'] + 1;
            processUpdate($u);
        }
    }
    usleep(200000);
}
