<?php
// schoolapi/import.php —— 批量发布成绩：上传 .xls / .xlsx，第一列姓名，第二列成绩
// multipart 字段：file（表格）、exam（考试名，可空）、course（科目，可空）
// 同「科目 + 考试名」重传会覆盖，方便改错后重新上传。
require_once 'db.php';
require_once 'roster.php';
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Cookie');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { echo '{}'; exit; }

function out($ok, $data = null, $err = '') {
    echo json_encode(array('ok' => $ok ? 1 : 0, 'data' => $data, 'err' => $err),
                     JSON_UNESCAPED_UNICODE);
    exit;
}
function fld($k, $default = '') {
    return isset($_POST[$k]) ? trim($_POST[$k]) : (isset($_GET[$k]) ? trim($_GET[$k]) : $default);
}

try {
    if (!isset($_FILES['file'])) out(false, null, '没有收到成绩表文件');
    $f = $_FILES['file'];
    if (!empty($f['error'])) out(false, null, '上传错误码 ' . $f['error']);

    $exam = fld('exam', '');
    if ($exam === '') $exam = '成绩_' . date('Y-m-d');
    $course = fld('course', '');
    if ($course === '') $course = '综合';

    // 直接解析上传的临时文件（自动识别老 xls / 新 xlsx）
    $tbl = table_auto($f['tmp_name']);
    if (!$tbl) out(false, null, '表格解析失败：请上传 WPS/Excel 的 .xls 或 .xlsx（第一列姓名，第二列成绩）');

    $pdo = db();
    $ids = sync_roster($pdo);          // 保证名单里的人都有稳定 id
    $map = isset($ids['students']) ? $ids['students'] : array();

    // 表头兜底：第一列含「姓名/名字」或第二列含「成绩/分数」时跳过该行
    $rows = array();
    foreach ($tbl as $row) {
        $n = isset($row[0]) ? trim($row[0]) : '';
        $s = isset($row[1]) ? trim($row[1]) : '';
        if ($n === '' && $s === '') continue;
        if (preg_match('/姓名|名字|学生|name/i', $n) && preg_match('/成绩|分数|score|分/i', $s)) continue;
        if ($n === '' || $s === '') continue;
        $rows[] = array('name' => $n, 'score' => $s);
    }
    if (!$rows) out(false, null, '表格里没有读到「姓名 + 成绩」两列数据');

    // 同科目同考试名覆盖，避免重复发布产生多条
    $del = $pdo->prepare("DELETE FROM sch_scores WHERE exam_name=? AND course_name=?");
    $del->execute(array($exam, $course));

    $ins = $pdo->prepare("INSERT INTO sch_scores (sid,cid,course_name,exam_name,score,published)
                          VALUES (?,?,?,?,?,1)");
    $imported = 0; $skipped = array();
    foreach ($rows as $r) {
        $key = 's:' . $r['name'];
        if (!isset($map[$key])) { $skipped[] = $r['name']; continue; }
        $ins->execute(array(intval($map[$key]), 1, $course, $exam, $r['score']));
        $imported++;
    }
    out(true, array('exam' => $exam, 'course' => $course,
                    'imported' => $imported, 'skipped' => $skipped,
                    'total' => count($rows)));
} catch (Exception $e) {
    out(false, null, '导入失败: ' . $e->getMessage());
}
