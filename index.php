<?php
// エラー報告設定
ini_set('display_errors', 1);
error_reporting(E_ALL);
header('Content-Type: text/html; charset=UTF-8');

date_default_timezone_set('Asia/Tokyo');

// 1. 設定読み込み
$config_file = __DIR__ . '/config.json';
$config = [
    'db_path' => 'cron.db',
    'updater_path' => './sh/deploy_cron.sh',
    'back_url' => '../'
];
if (file_exists($config_file)) {
    $loaded_config = json_decode(file_get_contents($config_file), true);
    if (is_array($loaded_config)) $config = array_merge($config, $loaded_config);
}

$db_file = __DIR__ . '/' . $config['db_path'];
$updater_script = __DIR__ . '/' . $config['updater_path'];
$back_url = $config['back_url'];

// 2. DB接続 & 3. アクション処理
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/actions.php';

// ★ 新規: AJAXによるステータス取得用API ★
if (isset($_GET['ajax_status'])) {
    header('Content-Type: application/json');
    
    try {
        // 全ジョブの最新ステータスを取得
        $sql = "
            SELECT 
                j.id, 
                s.start_time, 
                s.end_time, 
                s.exit_code 
            FROM jobs j
            LEFT JOIN job_status s ON j.id = s.job_id
        ";
        $statuses = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        
        $response = [];
        foreach ($statuses as $st) {
            // ビューと同じHTML生成ロジック
            $html = '';
            if (empty($st['start_time'])) {
                $html = '<span style="color: #999;">未実行</span>';
            } else {
                $start = date('m/d H:i:s', strtotime($st['start_time']));
                $html .= '<div style="display: inline;"><span style="color: #0d6efd; font-weight: bold;">開始：</span>' . $start . '</div>';
                
                if (!empty($st['end_time'])) {
                    $end = date('m/d H:i:s', strtotime($st['end_time']));
                    $html .= '<div style="display: inline;"><span style="color:rgb(106, 25, 135); font-weight: bold;">終了：</span>' . $end . '</div>';
                    
                    if ($st['exit_code'] !== null) {
                        if($st['exit_code'] != 0 ) {
                            $html .= '<div style="display: inline; color: #dc3545; font-weight: bold;">Err：' . intval($st['exit_code']) . '</div>';
                        }
                        else {
                            $html .= '<div style="display: inline; color:rgb(32, 185, 85); font-weight: bold;">Err：' . intval($st['exit_code']) . '</div>';
                        }
                    }
                } else {
                    $html .= '<div style="color: #fd7e14; font-weight: bold;">実行中...</div>';
                }
            }
            $response[$st['id']] = $html;
        }
        
        echo json_encode($response);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit; // HTMLを出力せずにここで終了
}

// 4. データ取得
$job_to_edit = null; 
$jobs = [];
$env_vars = []; 
$wrappers = [];
$cron_user_setting = 'root';

// 編集ID取得
if (isset($_GET['edit_id'])) {
    $edit_id = (int)$_GET['edit_id'];
    try {
        $stmt = $db->prepare("SELECT * FROM jobs WHERE id = ?");
        $stmt->execute([$edit_id]);
        $job_to_edit = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $error = "取得失敗"; }
}

// データ一覧取得
try {
    $sql = "
        SELECT 
            j.*, 
            s.start_time, 
            s.end_time, 
            s.exit_code 
        FROM jobs j
        LEFT JOIN job_status s ON j.id = s.job_id
        ORDER BY j.id DESC
    ";
    $jobs = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $env_vars = $db->query("SELECT * FROM environment_variables ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $wrappers = $db->query("SELECT * FROM wrappers ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->query("SELECT value FROM settings WHERE name = 'cron_user'");
    $setting_val = $stmt->fetchColumn();
    if ($setting_val) $cron_user_setting = $setting_val;
} catch (PDOException $e) {
    $error .= "データ取得エラー: " . $e->getMessage();
}
// 名前リストの抽出
$env_names = array_column($env_vars, 'name');
$wrapper_names = array_column($wrappers, 'name');

/**
 * コマンド文字列内の変数をハイライトする関数
 * HTMLエスケープ処理もここで行います
 */
function highlightCommand($command, $env_names, $wrapper_names) {
    // まず全体をエスケープして安全にする
    $safe_command = htmlspecialchars($command, ENT_QUOTES, 'UTF-8');

    // ラッパー変数のハイライト (${NAME} を置換)
    foreach ($wrapper_names as $name) {
        $target = '${' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '}';
        $replacement = '<span class="var-wrapper">' . $target . '</span>';
        $safe_command = str_replace($target, $replacement, $safe_command);
    }

    // 環境変数のハイライト (${NAME} を置換)
    foreach ($env_names as $name) {
        $target = '${' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '}';
        $replacement = '<span class="var-env">' . $target . '</span>';
        $safe_command = str_replace($target, $replacement, $safe_command);
    }

    return $safe_command;
}

// メッセージ整形
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'settings_updated') $message = "実行ユーザー設定を更新しました。";
    elseif ($_GET['msg'] === 'wrapper_added') $message = "ラッパー定義を登録/更新しました。";
    elseif ($_GET['msg'] === 'wrapper_deleted') $message = "ラッパー定義を削除しました。";
    elseif ($_GET['msg'] === 'applied') {
        $detail = isset($_GET['detail']) ? htmlspecialchars($_GET['detail']) : '';
        $message = "設定をCrontabに反映しました。" . ($detail ? "<br><small>$detail</small>" : "");
    }
    else $message = "処理が完了しました。";
}

// タブ判定
$current_tab = isset($_GET['tab']) ? $_GET['tab'] : 'job_manager';
if (isset($_GET['edit_id'])) $current_tab = 'job_manager';
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <title>Cron ジョブ管理 (SQLite)</title>
    <script src="https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js"></script>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <div class="container">
        <div class="header-container">
            <h1>🗓️ Cron ジョブ管理</h1>
            <div class="header-actions">
                <a href="<?= htmlspecialchars($back_url) ?>" class="back-button">⬅️ 戻る</a>
                <button id="openManual" class="manual-button">📖 マニュアル表示</button>
            </div>
        </div>
        
        <?php if ($message): ?><div class="message success"><?= $message ?></div><?php endif; ?>
        <?php if ($error): ?><div class="message error">🚨 エラー: <?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="tab">
            <button class="tablinks" onclick="openTab(event, 'job_manager')">ジョブ管理</button>
            <button class="tablinks" onclick="openTab(event, 'env_settings')">環境設定</button>
        </div>

        <?php require __DIR__ . '/views/tab_jobs.php'; ?>

        <?php require __DIR__ . '/views/tab_env.php'; ?>

    </div><div id="manualModal" class="modal">
        <div class="modal-content">
            <span class="close-button">&times;</span>
            <h2>📖 マニュアル</h2>
            <div id="manualContent" class="manual-body">Load...</div>
        </div>
    </div>

    <script>
        const currentTabId = '<?= $current_tab ?>';
        window.onload = function() {
            openTab(null, currentTabId);
        };
    </script>
    <script src="assets/script.js"></script>
</body>
</html>