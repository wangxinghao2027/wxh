<?php
// schoolapi/api.php —— 教学系统统一接口（阿贝云 PHP 虚拟主机）
// 单入口：POST/GET 传 action；返回统一 JSON {ok, data, err}
// v4.0：班别(C列) + 图片作业(学生图片/留言、老师批改图片/留言/评分) + 班级群 + 批量成绩
require_once 'db.php';
require_once 'roster.php';   // 账号名单实时直读 FTP 表格（name.xls / js.xls，自动识别 xls/xlsx）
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
function param($k, $default = '') {
    if (isset($_GET[$k])) return $_GET[$k];
    if (isset($_POST[$k])) return $_POST[$k];
    static $body = null;
    if ($body === null) {
        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);
        if (!is_array($body)) $body = array();
    }
    return isset($body[$k]) ? $body[$k] : $default;
}

/** 标题编码归一：非 UTF-8（如 GB2312 的 html）转成 UTF-8 */
function _to_utf8($s) {
    if (function_exists('mb_check_encoding') && mb_check_encoding($s, 'UTF-8')) return $s;
    if (function_exists('mb_convert_encoding')) return mb_convert_encoding($s, 'UTF-8', 'GB18030');
    if (function_exists('iconv')) return iconv('GB18030', 'UTF-8//IGNORE', $s);
    return $s;
}

/**
 * 实时读取 config.txt（每次请求都读，绝不缓存）。
 *   html xxx.cn / apikay xxx / model xxx
 * Key 绝不下发到 App，仅后端转发使用。
 */
function cfg_read() {
    $r = array('ok' => false, 'host' => '', 'key' => '', 'model' => '', 'last_err' => '');
    $p = dirname(__FILE__) . '/config.txt';
    if (!is_file($p) || !is_readable($p)) { $r['last_err'] = 'config.txt 尚未上传'; return $r; }
    $txt = @file_get_contents($p);
    if ($txt === false) { $r['last_err'] = 'config.txt 不可读'; return $r; }
    $txt = preg_replace('/^\xEF\xBB\xBF/', '', $txt);
    foreach (preg_split('/\r?\n/', $txt) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || $line[0] === ';') continue;
        if (!preg_match('/^(\S+)\s+(.+)$/', $line, $m)) continue;
        $k = strtolower($m[1]); $v = trim($m[2]);
        if ($k === 'html' || $k === 'url' || $k === 'host' || $k === 'base' || $k === 'api') $r['host'] = $v;
        elseif ($k === 'apikay' || $k === 'apikey' || $k === 'key' || $k === 'token' || $k === 'sk') $r['key'] = $v;
        elseif ($k === 'model') $r['model'] = $v;
    }
    if ($r['host'] === '') { $r['last_err'] = 'config.txt 缺少 html 行'; return $r; }
    $r['ok'] = true;
    return $r;
}

/** 把 html 配置补成可用的 chat/completions 端点 */
function ai_endpoint($host) {
    $h = trim($host);
    if (!preg_match('#^https?://#i', $h)) $h = 'https://' . $h;
    if (preg_match('#/(v1|api)/#i', $h) || stripos($h, 'chat/completions') !== false) return $h;
    return rtrim($h, '/') . '/v1/chat/completions';
}

/** 转发到 OpenAI 兼容接口；兼容多种返回体 */
function ai_request(&$c, $msg, $hist) {
    $url = ai_endpoint($c['host']);
    $model = $c['model'] !== '' ? $c['model'] : 'gpt-3.5-turbo';
    $messages = array();
    if (is_array($hist)) foreach ($hist as $h) {
        if (is_array($h) && isset($h['role']) && isset($h['content']))
            $messages[] = array('role' => strval($h['role']), 'content' => strval($h['content']));
    }
    $messages[] = array('role' => 'user', 'content' => $msg);
    if (count($messages) > 20) $messages = array_slice($messages, -20);
    $body = json_encode(array('model' => $model, 'messages' => $messages, 'temperature' => 0.7),
                        JSON_UNESCAPED_UNICODE);
    $hdr = array('Content-Type: application/json', 'Accept: application/json');
    if ($c['key'] !== '') $hdr[] = 'Authorization: Bearer ' . $c['key'];
    $ch = curl_init($url);
    curl_setopt_array($ch, array(
        CURLOPT_POST => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_POSTFIELDS => $body,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => true,
    ));
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch); curl_close($ch);
    if ($resp === false) { $c['last_err'] = '网络错误: ' . $err; return false; }
    $j = json_decode($resp, true);
    if (is_array($j)) {
        if (isset($j['choices'][0]['message']['content'])) return $j['choices'][0]['message']['content'];
        if (isset($j['choices'][0]['text'])) return $j['choices'][0]['text'];
        if (isset($j['data']['content'])) return $j['data']['content'];
        if (isset($j['answer'])) return $j['answer'];
        if (isset($j['content'])) return $j['content'];
        if (isset($j['error'])) {
            $e = is_string($j['error']) ? $j['error'] : json_encode($j['error'], JSON_UNESCAPED_UNICODE);
            $c['last_err'] = '接口返回错误: ' . $e; return false;
        }
    }
    if ($code >= 200 && $code < 300 && trim($resp) !== '')
        return function_exists('mb_substr') ? mb_substr($resp, 0, 4000, 'UTF-8') : substr($resp, 0, 4000);
    $c['last_err'] = 'HTTP ' . $code . ' 无法解析: ' . substr($resp, 0, 200);
    return false;
}

/** 实时扫描 gb/ 目录下所有 .html */
function news_scan() {
    $dir = dirname(__FILE__) . '/gb';
    $list = array();
    if (!is_dir($dir)) return $list;
    $files = @scandir($dir);
    if (!$files) return $list;
    foreach ($files as $f) {
        if ($f === '.' || $f === '..') continue;
        if (!preg_match('/\.html?$/i', $f)) continue;
        $p = $dir . '/' . $f;
        if (!is_file($p)) continue;
        $title = $f;
        $c = @file_get_contents($p);
        if ($c !== false && preg_match('/<title[^>]*>(.*?)<\/title>/is', $c, $m))
            $title = trim(_to_utf8(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8')));
        if ($title === '') $title = $f;
        $list[] = array('file' => $f, 'title' => $title,
                        'url' => 'gb/' . rawurlencode($f),
                        'mtime' => date('Y-m-d H:i:s', filemtime($p)),
                        'size' => filesize($p));
    }
    usort($list, function ($x, $y) { return strcmp($y['file'], $x['file']); });
    return $list;
}

try {
    $pdo = db();
    $a = param('action');
    // 每个请求都重新读一次 FTP 表格并增量同步（只增不删、id 稳定）——这就是「实时」
    $ids = sync_roster($pdo);
    $now = date('Y-m-d H:i:s');

    if ($a === 'ping') {
        $c2 = cfg_read();
        out(true, array('pong' => 1, 'time' => $now,
                        'students' => count(roster_students()),
                        'teachers' => count(roster_teachers()),
                        'classes' => count(roster_class_list()),
                        'news' => count(news_scan()),
                        'ai_configured' => $c2['ok'] ? 1 : 0));
    }

    // ===== 名单自检 =====
    if ($a === 'roster_status') {
        $sp = dirname(__FILE__) . '/name.xls'; $tp = dirname(__FILE__) . '/js.xls';
        $ss = array(); foreach (roster_students() as $s)
            $ss[] = array('name' => $s['name'], 'class_name' => $s['class_name'],
                          'last6' => substr($s['last6'], 0, 2) . '****',
                          'id' => isset($ids['students']['s:' . $s['name']]) ? $ids['students']['s:' . $s['name']] : 0);
        $ts = array(); foreach (roster_teachers() as $t)
            $ts[] = array('name' => $t['name'], 'subject' => $t['subject'],
                          'username' => $t['username'],
                          'id' => isset($ids['teachers']['t:' . $t['username']]) ? $ids['teachers']['t:' . $t['username']] : 0);
        $spHead = is_file($sp) ? strtoupper(bin2hex(substr(file_get_contents($sp), 0, 4))) : '';
        $spFmt = (substr($spHead, 0, 4) === '504B') ? 'xlsx(OOXML)' :
                 ((substr($spHead, 0, 8) === 'D0CF11E0') ? 'xls(BIFF8)' : '未知');
        out(true, array(
            'source' => 'FTP /web/schoolapi/name.xls + js.xls（A姓名 B证件/密码 C班别/科目）',
            'name_xls_mtime' => is_file($sp) ? date('Y-m-d H:i:s', filemtime($sp)) : '缺失',
            'name_xls_format' => $spFmt,
            'js_xls_mtime'   => is_file($tp) ? date('Y-m-d H:i:s', filemtime($tp)) : '缺失',
            'classes' => roster_class_list(), 'students' => $ss, 'teachers' => $ts));
    }

    // ===== 班别列表（name.xls 的 C 列，实时）=====
    if ($a === 'class_list') {
        out(true, roster_class_list());
    }

    // ===== 学生名单（教师录入成绩时选择用，不返回密码）=====
    if ($a === 'student_list') {
        $roster = roster_students();
        if ($roster) {
            $rows = array();
            foreach ($roster as $s)
                $rows[] = array('id' => isset($ids['students']['s:' . $s['name']]) ? $ids['students']['s:' . $s['name']] : 0,
                                'name' => $s['name'], 'class_name' => $s['class_name']);
            out(true, $rows);
        }
        $rows = $pdo->query("SELECT id,name,class_name FROM sch_students ORDER BY id")->fetchAll();
        out(true, $rows);
    }

    // ===== 登录：以 FTP 表格为准（实时），数据库仅提供稳定 id =====
    if ($a === 'student_login') {
        $name = trim(param('name'));
        $last6 = preg_replace('/\s+/', '', trim(param('last6')));
        if (strlen($last6) > 6) $last6 = substr($last6, -6);
        $cls = trim(param('class_name', ''));      // 班别（name.xls C 列）
        $roster = roster_students();
        if ($roster) {
            foreach ($roster as $s) {
                if ($s['name'] === $name && strcasecmp($s['last6'], $last6) === 0) {
                    // C 列有班别且 App 也传了班别时才校验；旧表/旧版留空自动兼容
                    if ($s['class_name'] !== '' && $cls !== '' && $s['class_name'] !== $cls) continue;
                    out(true, array('id' => isset($ids['students']['s:' . $name]) ? $ids['students']['s:' . $name] : 0,
                                    'name' => $s['name'], 'class_name' => $s['class_name']));
                }
            }
            out(false, null, '姓名、身份证后六位或班别不正确（以 FTP 名单为准）');
        }
        $st = $pdo->prepare("SELECT id,name,class_name FROM sch_students WHERE name=? AND REPLACE(last6,' ','')=? LIMIT 1");
        $st->execute(array($name, $last6));
        $r = $st->fetch();
        out($r ? true : false, $r ? $r : null, $r ? '' : '姓名或身份证后六位不正确');
    }
    if ($a === 'teacher_login') {
        $u = preg_replace('/\s+/', '', trim(param('username')));
        $p = preg_replace('/\s+/', '', trim(param('password')));
        $roster = roster_teachers();
        if ($roster) {
            foreach ($roster as $t) {
                if (strcasecmp($t['username'], $u) === 0 && strcasecmp($t['password'], $p) === 0) {
                    out(true, array('id' => isset($ids['teachers']['t:' . $t['username']]) ? $ids['teachers']['t:' . $t['username']] : 0,
                                    'name' => $t['name'], 'subject' => $t['subject']));
                }
            }
            out(false, null, '用户名或密码不正确（以 FTP 名单为准）');
        }
        $st = $pdo->prepare("SELECT id,name,'' AS subject FROM sch_teachers WHERE REPLACE(username,' ','')=? AND REPLACE(pwd,' ','')=? LIMIT 1");
        $st->execute(array($u, $p));
        $r = $st->fetch();
        out($r ? true : false, $r ? $r : null, $r ? '' : '用户名或密码不正确');
    }

    // ===== 作业列表：学生视角附带自己的图片/留言/批改结果 =====
    if ($a === 'homework_list') {
        $sid = intval(param('sid', 0)); $cid = intval(param('cid', 1));
        $st = $pdo->prepare("SELECT id,title,descr AS description,deadline FROM sch_homeworks WHERE cid=? ORDER BY id DESC");
        $st->execute(array($cid));
        $rows = $st->fetchAll();
        $sub = $pdo->prepare("SELECT file_name,score,comment,image,student_msg,teacher_msg,grade_image,created_at,graded_at
                              FROM sch_submissions WHERE hid=? AND sid=? ORDER BY id DESC LIMIT 1");
        foreach ($rows as &$r) {
            $r['submit_path'] = null; $r['score'] = null;
            $r['image'] = ''; $r['student_msg'] = '';
            $r['teacher_msg'] = ''; $r['grade_image'] = '';
            if ($sid > 0) {
                $sub->execute(array($r['id'], $sid));
                $s = $sub->fetch();
                if ($s) {
                    $r['submit_path'] = $s['file_name'];
                    $r['score'] = $s['score'];
                    $r['image'] = $s['image'];
                    $r['student_msg'] = $s['student_msg'];
                    $tm = isset($s['teacher_msg']) ? $s['teacher_msg'] : '';
                    $r['teacher_msg'] = ($tm !== '' && $tm !== null) ? $tm : $s['comment'];
                    $r['grade_image'] = $s['grade_image'];
                }
            }
        }
        unset($r);
        out(true, $rows);
    }

    // ===== 成绩 =====
    if ($a === 'scores') {
        $sid = intval(param('sid', 0));
        $st = $pdo->prepare("SELECT course_name,exam_name,score FROM sch_scores WHERE sid=? AND published=1 ORDER BY id");
        $st->execute(array($sid));
        out(true, $st->fetchAll());
    }

    // ===== 某作业的提交列表（教师看图片作业 + 学生留言）=====
    if ($a === 'submissions') {
        $hid = intval(param('hid', 0));
        $st = $pdo->prepare("SELECT s.id, st.name, s.score, s.file_name, s.comment,
                                    s.image, s.student_msg, s.teacher_msg, s.grade_image,
                                    s.created_at, s.graded_at
                             FROM sch_submissions s LEFT JOIN sch_students st ON st.id=s.sid
                             WHERE s.hid=? ORDER BY s.id DESC");
        $st->execute(array($hid));
        $rows = $st->fetchAll();
        foreach ($rows as &$r) {
            if (!isset($r['teacher_msg']) || $r['teacher_msg'] === '') $r['teacher_msg'] = $r['comment'];
        }
        unset($r);
        out(true, $rows);
    }

    // ===== 学生提交/重交：图片 + 留言（重交会清掉旧批改）=====
    if ($a === 'homework_submit') {
        $sid = intval(param('sid')); $hid = intval(param('hid'));
        $image = trim(param('image', ''));
        $msg = trim(param('student_msg', ''));
        $fn = trim(param('file_name', ''));
        $st = $pdo->prepare("SELECT id FROM sch_submissions WHERE hid=? AND sid=? ORDER BY id DESC LIMIT 1");
        $st->execute(array($hid, $sid));
        $old = $st->fetch();
        if ($old) {
            $u = $pdo->prepare("UPDATE sch_submissions SET image=?, student_msg=?, file_name=?,
                                score=NULL, comment='', teacher_msg='', grade_image='',
                                created_at=?, graded_at='' WHERE id=?");
            $u->execute(array($image, $msg, $fn, $now, $old['id']));
            out(true, array('id' => intval($old['id']), 'updated' => 1));
        }
        $i = $pdo->prepare("INSERT INTO sch_submissions (hid,sid,file_name,image,student_msg,created_at)
                            VALUES (?,?,?,?,?,?)");
        $i->execute(array($hid, $sid, $fn, $image, $msg, $now));
        out(true, array('id' => intval($pdo->lastInsertId())));
    }

    // ===== 教师发布作业 =====
    if ($a === 'homework_publish') {
        $title = trim(param('title')); $desc = trim(param('desc'));
        $dl = trim(param('deadline')); $cid = intval(param('cid', 1));
        if ($title === '') out(false, null, '标题不能为空');
        $st = $pdo->prepare("INSERT INTO sch_homeworks (cid,title,descr,deadline) VALUES (?,?,?,?)");
        $st->execute(array($cid, $title, $desc, $dl));
        out(true, array('id' => intval($pdo->lastInsertId())));
    }

    // ===== 批改：评分 + 老师留言 + 批改图片 =====
    if ($a === 'grade') {
        $id = intval(param('sub_id')); $score = trim(param('score'));
        $comment = trim(param('comment'));
        $gimg = trim(param('grade_image', ''));
        $st = $pdo->prepare("UPDATE sch_submissions SET score=?, comment=?, teacher_msg=?,
                             grade_image=?, graded_at=? WHERE id=?");
        $st->execute(array($score, $comment, $comment, $gimg, $now, $id));
        out(true, array('affected' => $st->rowCount()));
    }

    // ===== 录入单条成绩 =====
    if ($a === 'add_score') {
        $sid = intval(param('sid')); $cid = intval(param('cid', 1));
        $exam = trim(param('exam')); $score = trim(param('score'));
        if ($exam === '') out(false, null, '考试名不能为空');
        $st = $pdo->prepare("INSERT INTO sch_scores (sid,cid,course_name,exam_name,score) VALUES (?,?,?,?,?)");
        $st->execute(array($sid, $cid, '综合', $exam, $score));
        out(true, array('id' => intval($pdo->lastInsertId())));
    }

    // ===== 公布成绩 =====
    if ($a === 'publish_scores') {
        $cid = intval(param('cid', 1)); $exam = trim(param('exam'));
        $st = $pdo->prepare("UPDATE sch_scores SET published=1 WHERE cid=? AND exam_name=?");
        $st->execute(array($cid, $exam));
        out(true, array('affected' => $st->rowCount()));
    }

    // ===== 开始授课 =====
    if ($a === 'start_live') {
        $cid = intval(param('cid', 1)); $title = trim(param('title'));
        $content = trim(param('content'));
        $st = $pdo->prepare("INSERT INTO sch_lives (cid,title,content) VALUES (?,?,?)");
        $st->execute(array($cid, $title, $content));
        out(true, array('id' => intval($pdo->lastInsertId())));
    }

    // ===== 班级群：消息列表（按班别隔离，最新 100 条，正序返回）=====
    if ($a === 'group_list') {
        $cls = trim(param('class_name', ''));
        if ($cls === '') $cls = '全校';
        $lim = intval(param('limit', 100));
        if ($lim < 1 || $lim > 200) $lim = 100;
        $st = $pdo->prepare("SELECT id,sender_role,sender_name,kind,content,image,created_at
                             FROM sch_messages WHERE class_name=? ORDER BY id DESC LIMIT " . $lim);
        $st->execute(array($cls));
        out(true, array_reverse($st->fetchAll()));
    }

    // ===== 班级群：发文字 / 发图片 =====
    if ($a === 'group_send') {
        $cls = trim(param('class_name', ''));
        if ($cls === '') $cls = '全校';
        $role = trim(param('sender_role', 'student'));
        if ($role !== 'teacher') $role = 'student';
        $sname = trim(param('sender_name', ''));
        $kind = trim(param('kind', 'text'));
        $content = trim(param('content', ''));
        $image = trim(param('image', ''));
        if ($kind === 'image') {
            if ($image === '') out(false, null, '图片不能为空');
        } else {
            $kind = 'text';
            if ($content === '') out(false, null, '消息不能为空');
        }
        $st = $pdo->prepare("INSERT INTO sch_messages
            (class_name,sender_role,sender_id,sender_name,kind,content,image,created_at)
            VALUES (?,?,?,?,?,?,?,?)");
        $st->execute(array($cls, $role, intval(param('sender_id', 0)), $sname,
                           $kind, $content, $image, $now));
        out(true, array('id' => intval($pdo->lastInsertId())));
    }

    // ===== 校园事 =====
    if ($a === 'news_list') {
        out(true, news_scan());
    }

    // ===== 小竹 AI 状态 / 对话 =====
    if ($a === 'ai_status') {
        $c = cfg_read();
        out(true, array('configured' => $c['ok'] ? 1 : 0,
                        'host' => $c['host'], 'has_key' => ($c['key'] !== '' ? 1 : 0),
                        'model' => $c['model'], 'message' => $c['last_err']));
    }
    if ($a === 'ai_chat') {
        $msg = trim(param('message', ''));
        $hist = param('history', array());
        $c = cfg_read();
        if (!$c['ok'])
            out(false, null, '小竹 AI 还没配置好：请把 config.txt 上传到 /web/schoolapi/（含 html 与 apikay 两行）');
        if ($msg === '') out(false, null, '消息不能为空');
        $reply = ai_request($c, $msg, $hist);
        if ($reply === false) out(false, null, 'AI 接口调用失败：' . $c['last_err']);
        out(true, array('reply' => $reply));
    }

    out(false, null, '未知 action: ' . $a);
} catch (Exception $e) {
    out(false, null, '服务器错误: ' . $e->getMessage());
}
