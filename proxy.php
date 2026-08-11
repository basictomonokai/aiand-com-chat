<?php
// ==============================================================================
// SF-OS AI Chat - aiand.com API Proxy Script (Scraper & Streamer Included)
// ==============================================================================

// 1. タイムアウトおよびメモリ制限の緩和（レンタルサーバー向け調整）
@set_time_limit(180); // 処理時間を最大3分に設定（スクレイピング＋AI生成時間）
@ini_set('memory_limit', '256M');

// 2. レンタルサーバー等のバッファリング対策・ヘッダー設定
@ini_set('zlib.output_compression', 'Off');
@ini_set('output_buffering', 'Off');
if (function_exists('apache_setenv')) {
    @apache_setenv('no-gzip', '1');
}

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
header('X-Accel-Buffering: no'); // Nginx系リバースプロキシのバッファリング無効化

// 既存のバッファを全てクリアしてリアルタイム出力を有効化
while (ob_get_level() > 0) {
    ob_end_clean();
}
ob_implicit_flush(true);

// 3. CORS ヘッダー
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, X-Proxy-Auth");
header("Access-Control-Allow-Methods: POST, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo "data: " . json_encode(["error" => ["message" => "Invalid request method."]]) . "\n\n";
    exit();
}

// 4. API Key の取得
$headers = getallheaders();
$apiKey = '';
if (isset($headers['X-Proxy-Auth'])) {
    $apiKey = str_replace('Bearer ', '', $headers['X-Proxy-Auth']);
} elseif (isset($headers['x-proxy-auth'])) {
    $apiKey = str_replace('Bearer ', '', $headers['x-proxy-auth']);
}

if (empty($apiKey)) {
    echo "data: " . json_encode(["error" => ["message" => "API Key is missing."]]) . "\n\n";
    exit();
}

// 5. リクエストボディの読み込み
$rawInput = file_get_contents('php://input');
$requestData = json_decode($rawInput, true);

if (!$requestData || !isset($requestData['messages'])) {
    echo "data: " . json_encode(["error" => ["message" => "Invalid JSON payload."]]) . "\n\n";
    exit();
}

// ==============================================================================
// 6. スクレイピング & URL展開 補助関数群
// ==============================================================================

/**
 * URLからWebページを取得する（タイムアウト考慮）
 */
function fetchWebPage($url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8); // 1ページあたり最大8秒でタイムアウト
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    
    $html = curl_exec($ch);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // 取得失敗、HTTPエラー、またはHTML/テキスト系以外のバイナリファイルはスキップ
    if ($httpCode !== 200 || !$html) {
        return null;
    }
    if ($contentType && !preg_match('/(text\/html|text\/plain|application\/xhtml\+xml)/i', $contentType)) {
        return null; // 画像やPDFなどのバイナリ誤爆防止
    }

    return $html;
}

/**
 * HTMLから不要タグを除去してテキスト整形
 */
function extractCleanText($html) {
    // スクリプト、スタイル、不要タグの除去
    $html = preg_replace('/<(script|style|svg|noscript|header|footer|nav|form)[\b>].*?<\/\1>/is', '', $html);
    
    // 文字化け防止のためのエンコーディング変換処理
    if (function_exists('mb_convert_encoding')) {
        $encoding = mb_detect_encoding($html, ['UTF-8', 'SJIS', 'EUC-JP', 'ASCII'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $html = mb_convert_encoding($html, 'UTF-8', $encoding);
        }
    }

    // タグの除去と改行・空白の整形
    $text = strip_tags($html);
    $lines = explode("\n", $text);
    $cleanLines = [];

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed !== '') {
            $cleanLines[] = $trimmed;
        }
    }

    $fullText = implode("\n", $cleanLines);

    // 1ページあたりの最大文字数制限（プロンプト溢れ対策：3000文字）
    if (mb_strlen($fullText, 'UTF-8') > 3000) {
        $fullText = mb_substr($fullText, 0, 3000, 'UTF-8') . "\n...[以降省略]";
    }

    return $fullText;
}

/**
 * プロンプト内のURLを検知してコンテキストを追加拡張する
 */
function processMessagesWithWebSearch(&$messages) {
    $maxUrlsToFetch = 2; // 1回のリクエストで取得する最大URL数（処理遅延防止）
    $fetchedCount = 0;

    for ($i = count($messages) - 1; $i >= 0; $i--) {
        if ($messages[$i]['role'] === 'user') {
            $content = $messages[$i]['content'];
            $textToSearch = '';

            if (is_string($content)) {
                $textToSearch = $content;
            } elseif (is_array($content)) {
                foreach ($content as $part) {
                    if (isset($part['type']) && $part['type'] === 'text') {
                        $textToSearch .= $part['text'] . " ";
                    }
                }
            }

            // URLの抽出（http / https）
            if (preg_match_all('/https?:\/\/[^\s\<\>"\']+/i', $textToSearch, $matches)) {
                $urls = array_unique($matches[0]);
                $appendedContext = "";

                foreach ($urls as $url) {
                    if ($fetchedCount >= $maxUrlsToFetch) break;

                    $html = fetchWebPage($url);
                    if ($html) {
                        $extractedText = extractCleanText($html);
                        if (!empty($extractedText)) {
                            $appendedContext .= "\n\n--- 参照Webページデータ ({$url}) ---\n" . $extractedText . "\n--- エンドデータ ---";
                            $fetchedCount++;
                        }
                    }
                }

                // 抽出したテキストをユーザープロンプトの末尾に結合
                if (!empty($appendedContext)) {
                    if (is_string($messages[$i]['content'])) {
                        $messages[$i]['content'] .= $appendedContext;
                    } elseif (is_array($messages[$i]['content'])) {
                        $messages[$i]['content'][] = [
                            'type' => 'text',
                            'text' => $appendedContext
                        ];
                    }
                }
            }
            break; // 直近のユーザーメッセージのみ処理して終了
        }
    }
}

// ==============================================================================
// 7. メイン処理：URL解析 ＆ aiand.com へのストリーミング中継
// ==============================================================================

// メッセージ内のURLスクレイピング実行
processMessagesWithWebSearch($requestData['messages']);

// aiand API 用エンドポイント
$targetUrl = 'https://api.aiand.com/v1/chat/completions';

$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $targetUrl);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($requestData));
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    'Content-Type: application/json',
    'Authorization: Bearer ' . $apiKey
]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, false); // 直接出力ストリームへ流す
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_TIMEOUT, 120); // aiand API の応答タイムアウト（2分）

// aiand APIからのレスポンスを受信しながら即座にクライアントへフラッシュするコールバック
curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($curl, $data) {
    echo $data;
    if (ob_get_level() > 0) {
        ob_flush();
    }
    flush();
    return strlen($data);
});

$response = curl_exec($ch);

if (curl_errno($ch)) {
    $errorMsg = curl_error($ch);
    echo "data: " . json_encode(["error" => ["message" => "Proxy Curl Error: " . $errorMsg]]) . "\n\n";
}

curl_close($ch);
exit();