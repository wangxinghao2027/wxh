<?php
// schoolapi/file.php —— 文件通道（作业图片 / 批改图片 / 班级群图片 / 成绩表）
// 目录白名单隔离；图片可直接用 view 输出，供 App 预览与保存。
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Cookie');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { echo '{}'; exit; }

function out($ok, $data = null, $err = '') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok' => $ok ? 1 : 0, 'data' => $data, 'err' => $err),
                     JSON_UNESCAPED_UNICODE);
    exit;
}
function gp($k, $default = '') {
    if (isset($_GET[$k])) return $_GET[$k];
    if (isset($_POST[$k])) return $_POST[$k];
    return $default;
}
function action() {
    $a = gp('action', '');
    if ($a !== '') return $a;
    $raw = file_get_contents('php://input');
    $b = json_decode($raw, true);
    return (is_array($b) && isset($b['action'])) ? $b['action'] : '';
}

$ALLOW_DIRS = array('homework', 'grade', 'group', 'scores', 'temp');
$IMG_EXTS   = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp');
$BAD_EXTS   = array('php', 'php3', 'php5', 'asp', 'aspx', 'jsp', 'exe', 'sh', 'cgi', 'pl', 'py');

function dir_of($allow) {
    $d = strtolower(trim(gp('dir', 'homework')));
    $d = preg_replace('/[^a-z0-9_]/', '', $d);
    if (!in_array($d, $allow, true)) $d = 'homework';
    $p = dirname(__FILE__) . '/' . $d;
    if (!is_dir($p)) @mkdir($p, 0755, true);
    return array($d, $p);
}
function ext_of($name) {
    $e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    return preg_replace('/[^a-z0-9]/', '', $e);
}
function safe_name($name) {
    if (strpos($name, '..') !== false || strpos($name, '/') !== false || strpos($name, '\\') !== false) return '';
    return basename($name);
}

$a = action();

// ===== 上传（multipart：action=upload & file，可选 dir / kind=image）=====
if ($a === 'upload') {
    if (!isset($_FILES['file'])) out(false, null, '没有收到文件');
    $f = $_FILES['file'];
    if (!empty($f['error'])) out(false, null, '上传错误码 ' . $f['error']);
    $orig = $f['name'];
    $ext = ext_of($orig);
    $kind = strtolower(trim(gp('kind', '')));
    if ($kind === 'image' && !in_array($ext, $IMG_EXTS, true))
        out(false, null, '只支持图片格式：jpg / png / gif / webp / bmp');
    if (in_array($ext, $BAD_EXTS, true)) out(false, null, '不允许上传该类型文件');
    if (strlen($ext) > 8) $ext = substr($ext, 0, 8);
    list($d, $DIR) = dir_of($ALLOW_DIRS);
    // 纯 ASCII 文件名 + 时间戳，避开 IIS 中文编码，且不会覆盖
    $name = 'f_' . date('Ymd_His') . '_' . mt_rand(1000, 9999) . ($ext ? '.' . $ext : '.dat');
    $dest = $DIR . '/' . $name;
    $saved = @move_uploaded_file($f['tmp_name'], $dest);
    if (!$saved) $saved = @rename($f['tmp_name'], $dest);
    if (!$saved) $saved = @copy($f['tmp_name'], $dest);
    if (!$saved) out(false, null, '保存文件失败（目录不可写）');
    out(true, array('name' => $name, 'dir' => $d, 'display' => $orig, 'size' => $f['size'],
                    'url' => 'file.php?action=view&dir=' . $d . '&name=' . rawurlencode($name)));
}

// ===== 图片直链（供预览 / WebView）=====
if ($a === 'view') {
    list($d, $DIR) = dir_of($ALLOW_DIRS);
    $name = safe_name(gp('name', ''));
    if ($name === '') out(false, null, '文件名不合法');
    $ext = ext_of($name);
    if (!in_array($ext, $IMG_EXTS, true)) out(false, null, '不是图片文件');
    $p = $DIR . '/' . $name;
    if (!is_file($p)) out(false, null, '图片不存在');
    $mime = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
                  'gif' => 'image/gif', 'webp' => 'image/webp', 'bmp' => 'image/bmp');
    header('Content-Type: ' . $mime[$ext]);
    header('Content-Length: ' . filesize($p));
    header('Cache-Control: public, max-age=86400');
    readfile($p);
    exit;
}

// ===== 列表 =====
if ($a === 'file_list') {
    list($d, $DIR) = dir_of($ALLOW_DIRS);
    $files = array();
    if (is_dir($DIR)) {
        foreach (scandir($DIR) as $n) {
            if ($n === '.' || $n === '..') continue;
            $p = $DIR . '/' . $n;
            if (!is_file($p)) continue;
            $files[] = array('name' => $n, 'dir' => $d, 'size' => filesize($p),
                             'time' => date('Y-m-d H:i', filemtime($p)));
        }
    }
    usort($files, function ($x, $y) { return strcmp($y['time'], $x['time']); });
    out(true, $files);
}

// ===== 下载（任意类型，需带 dir）=====
if ($a === 'download') {
    list($d, $DIR) = dir_of($ALLOW_DIRS);
    $name = safe_name(gp('name', ''));
    if ($name === '') out(false, null, '文件名不合法');
    $p = $DIR . '/' . $name;
    if (!is_file($p)) out(false, null, '文件不存在');
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($p));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    readfile($p);
    exit;
}

out(false, null, '未知 action: ' . $a);
