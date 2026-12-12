<?php
// roster.php —— 账号名单「实时」数据源：直接读取网站目录下的 FTP 表格
//
// 设计目标：用户往 FTP 覆盖 name.xls / js.xls 后，登录立即按新名单生效，
//          不需要任何「导入」操作，不需要重打包 APK，不需要常驻进程。
//
// v2：按文件头自动识别两种格式，解决「存成 xlsx 但文件名仍叫 .xls」导致解析出 0 人：
//      · PK..  (ZIP/OOXML)  -> xlsx_table()  ZipArchive + sharedStrings + sheet1
//      · D0CF..(OLE2/BIFF8) -> xls_table()   SST + LABELSST 全局扫描
//      零第三方库，解析失败返回空数组，调用方自动回退数据库旧名单，系统不会崩。

function _ru16($d, $p) { $v = unpack('v', substr($d, $p, 2)); return $v[1]; }
function _ru32($d, $p) { $v = unpack('V', substr($d, $p, 4)); return $v[1]; }

function _xls_str($raw, $high) {
    if (!$high) return $raw;                       // 压缩存储：单字节 ASCII/Latin-1
    if (function_exists('mb_convert_encoding'))
        return mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
    if (function_exists('iconv'))
        return iconv('UTF-16LE', 'UTF-8//IGNORE', $raw);
    $s = '';
    for ($i = 0; $i + 1 < strlen($raw); $i += 2) $s .= chr(ord($raw[$i]));
    return $s;
}

/** 把 (行,列)->值 的稀疏表组装成二维数组：丢空行、丢表头行 */
function _rows_from_cells($cells, $maxr, $maxc) {
    if ($maxr < 0) return array();
    $head = array('姓名', '学生姓名', '教师姓名', '名字', 'name', '学号',
                  '身份证号', '证件号', '身份证', '用户名', '账号', '密码', '序号');
    $tbl = array();
    for ($r = 0; $r <= $maxr; $r++) {
        $row = array();
        for ($c = 0; $c <= $maxc; $c++) {
            $k = $r . ':' . $c;
            $row[] = isset($cells[$k]) ? $cells[$k] : '';
        }
        if (implode('', $row) === '') continue;
        if (in_array(trim($row[0]), $head, true)) continue;   // 表头行
        $tbl[] = $row;
    }
    return $tbl;
}

/** 数字转文本：95.0 -> "95"，避免成绩带一串 0 */
function _num_str($v) {
    if (!is_numeric($v)) return '0';
    $s = rtrim(rtrim(sprintf('%.6F', floatval($v)), '0'), '.');
    return ($s === '' || $s === '-0') ? '0' : $s;
}

/** BIFF8 RK 值解码（整数标志位 / double 高 30 位） */
function _rk_num($rk) {
    $u = $rk & 0xFFFFFFFF;
    if (($u & 0x02) != 0) {
        $signed = ($u >= 0x80000000) ? $u - 0x100000000 : $u;
        return _num_str($signed >> 2);
    }
    $a = @unpack('d', pack('V2', 0, $u & 0xFFFFFFFC));
    return _num_str($a ? $a[1] : 0);
}

/** 解析 BIFF8 字符串（用于 LABEL 0x0204，格式同 SST 内单条字符串） */
function _xls_label($d, $p, $end) {
    if ($p + 3 > $end) return '';
    $cch = _ru16($d, $p); $flags = ord($d[$p + 2]); $p += 3;
    $high = $flags & 0x01; $crun = 0; $cext = 0;
    if ($flags & 0x08) { if ($p + 2 > $end) return ''; $crun = _ru16($d, $p); $p += 2; }
    if ($flags & 0x04) { if ($p + 4 > $end) return ''; $cext = _ru32($d, $p); $p += 4; }
    $nb = $high ? $cch * 2 : $cch;
    if ($p + $nb + $crun * 4 + $cext > $end) return '';
    return _xls_str(substr($d, $p, $nb), $high);
}

/**
 * 老式 .xls (BIFF8/OLE2)：全局扫描 SST(0x00FC)，再扫描单元格记录
 *   LABELSST(0x00FD) 字符串 / LABEL(0x0204) 字符串
 *   NUMBER(0x0203) / RK(0x027E) / MULRK(0x00BD) 数字  ← 成绩表第二列必需
 */
function xls_table($path) {
    if (!is_file($path) || !is_readable($path)) return array();
    $d = @file_get_contents($path);
    if ($d === false || strlen($d) < 64) return array();
    $n = strlen($d);

    // ---- 1) 定位并解析 SST（共享字符串表）----
    $sst = array();
    for ($i = 0; $i <= $n - 12; $i++) {
        $op = _ru16($d, $i); $ln = _ru16($d, $i + 2);
        if ($op != 0x00FC || $ln < 8 || $ln > 8192 || $i + 4 + $ln > $n) continue;
        $total = _ru32($d, $i + 4); $uniq = _ru32($d, $i + 8);
        if ($uniq < 1 || $uniq > 2000 || $total < $uniq || $total > $uniq * 4) continue;
        $p = $i + 12; $end = $i + 4 + $ln; $arr = array(); $ok = true;
        for ($k = 0; $k < $uniq; $k++) {
            if ($p + 3 > $end) { $ok = false; break; }
            $cch = _ru16($d, $p); $flags = ord($d[$p + 2]); $p += 3;
            $high = $flags & 0x01; $crun = 0; $cext = 0;
            if ($flags & 0x08) {
                if ($p + 2 > $end) { $ok = false; break; }
                $crun = _ru16($d, $p); $p += 2;
            }
            if ($flags & 0x04) {
                if ($p + 4 > $end) { $ok = false; break; }
                $cext = _ru32($d, $p); $p += 4;
            }
            $nb = $high ? $cch * 2 : $cch;
            if ($p + $nb + $crun * 4 + $cext > $end) { $ok = false; break; }
            $arr[] = _xls_str(substr($d, $p, $nb), $high);
            $p += $nb + $crun * 4 + $cext;
        }
        if ($ok && count($arr) == $uniq) { $sst = $arr; break; }
    }

    // ---- 2) 扫描所有单元格记录（字符串 + 数字）----
    $cells = array(); $maxr = -1; $maxc = -1;
    for ($i = 0; $i <= $n - 10; $i++) {
        $op = _ru16($d, $i); $ln = _ru16($d, $i + 2);
        if ($ln < 6 || $ln > 8192 || $i + 4 + $ln > $n) continue;
        $p = $i + 4;                       // payload 起点
        $end = $p + $ln;
        $r = _ru16($d, $p); $c = _ru16($d, $p + 2);
        if ($r > 2000 || $c > 50) continue;

        if ($op === 0x00FD) {              // LABELSST
            if ($ln < 10) continue;
            $idx = _ru32($d, $p + 6);
            if ($idx >= count($sst)) continue;
            $cells[$r . ':' . $c] = trim($sst[$idx]);
        } elseif ($op === 0x0204) {        // LABEL（内嵌字符串）
            $cells[$r . ':' . $c] = trim(_xls_label($d, $p + 6, $end));
        } elseif ($op === 0x0203) {        // NUMBER：double
            if ($ln < 14) continue;
            $a = @unpack('d', substr($d, $p + 6, 8));
            if (!$a) continue;
            $cells[$r . ':' . $c] = _num_str($a[1]);
        } elseif ($op === 0x027E) {        // RK
            if ($ln < 10) continue;
            $cells[$r . ':' . $c] = _rk_num(_ru32($d, $p + 6));
        } elseif ($op === 0x00BD) {        // MULRK：一行里连续多个数字
            if ($ln < 10) continue;
            $first = _ru16($d, $p + 2);
            $last  = _ru16($d, $end - 2);
            $cnt = $last - $first + 1;
            if ($cnt < 1 || $cnt > 50) continue;
            for ($k = 0; $k < $cnt; $k++) {
                $off = $p + 4 + $k * 6;
                if ($off + 6 > $end) break;
                $cc = $first + $k;
                $cells[$r . ':' . $cc] = _rk_num(_ru32($d, $off + 2));
                if ($cc > $maxc) $maxc = $cc;
            }
            if ($r > $maxr) $maxr = $r;
            continue;
        } else {
            continue;
        }
        if ($r > $maxr) $maxr = $r;
        if ($c > $maxc) $maxc = $c;
    }
    return _rows_from_cells($cells, $maxr, $maxc);
}

/** 列字母 -> 0 基索引：A=0, B=1, ... AA=26 */
function _col_index($letters) {
    $n = 0;
    foreach (str_split(strtoupper($letters)) as $ch) $n = $n * 26 + (ord($ch) - 64);
    return $n - 1;
}

/** 去掉 xmlns 声明后再交给 SimpleXML，绕开默认命名空间取值问题 */
function _sx($xml) {
    $xml = preg_replace('/\sxmlns(:\w+)?="[^"]*"/', '', $xml);
    return @simplexml_load_string($xml);
}

/** .xlsx (OOXML/ZIP)：ZipArchive 读 sharedStrings.xml + 第一张 worksheet */
function xlsx_table($path) {
    if (!is_file($path) || !is_readable($path)) return array();
    if (!class_exists('ZipArchive')) return array();
    $z = new ZipArchive();
    if (@$z->open($path) !== true) return array();

    // 定位 sharedStrings.xml（有的生成器路径带前缀）
    $ssXml = $z->getFromName('xl/sharedStrings.xml');
    if ($ssXml === false) {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $nm = $z->getNameIndex($i);
            if (stripos($nm, 'sharedStrings') !== false) { $ssXml = $z->getFromName($nm); break; }
        }
    }
    $shared = array();
    if ($ssXml !== false) {
        $xml = _sx($ssXml);
        if ($xml) foreach ($xml->si as $si) {
            $txt = '';
            if (isset($si->t)) $txt .= (string)$si->t;
            if (isset($si->r)) foreach ($si->r as $rr) $txt .= (string)$rr->t;
            $shared[] = $txt;
        }
    }

    // 定位第一张 worksheet
    $sheetXml = $z->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        for ($i = 0; $i < $z->numFiles; $i++) {
            $nm = $z->getNameIndex($i);
            if (preg_match('#xl/worksheets/sheet\d+\.xml#i', $nm)) { $sheetXml = $z->getFromName($nm); break; }
        }
    }
    $z->close();
    if ($sheetXml === false) return array();

    $xml = _sx($sheetXml);
    if (!$xml || !isset($xml->sheetData)) return array();
    $cells = array(); $maxr = -1; $maxc = -1;
    foreach ($xml->sheetData->row as $row) {
        foreach ($row->c as $c) {
            $ref = isset($c['r']) ? (string)$c['r'] : '';
            if (!preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) continue;
            $col = _col_index($m[1]); $r = intval($m[2]) - 1;
            $t = isset($c['t']) ? (string)$c['t'] : '';
            $val = '';
            if ($t === 'inlineStr') {
                if (isset($c->is)) {
                    if (isset($c->is->t)) $val .= (string)$c->is->t;
                    if (isset($c->is->r)) foreach ($c->is->r as $rr) $val .= (string)$rr->t;
                }
            } elseif (isset($c->v)) {
                $v = (string)$c->v;
                if ($t === 's') $val = isset($shared[intval($v)]) ? $shared[intval($v)] : '';
                else $val = $v;
            }
            $cells[$r . ':' . $col] = trim($val);
            if ($r > $maxr) $maxr = $r;
            if ($col > $maxc) $maxc = $col;
        }
    }
    return _rows_from_cells($cells, $maxr, $maxc);
}

/** 按文件头自动选解析器；兜底两种都试，取行数多者 */
function table_auto($path) {
    if (!is_file($path) || !is_readable($path)) return array();
    $h = @file_get_contents($path, false, null, 0, 8);
    if ($h === false) return array();
    if (substr($h, 0, 2) === 'PK') return xlsx_table($path);          // xlsx
    if (substr($h, 0, 4) === "\xD0\xCF\x11\xE0") return xls_table($path); // 老 xls
    $a = xls_table($path); $b = xlsx_table($path);
    return count($b) > count($a) ? $b : $a;
}

/** 学生名单：A列姓名，B列身份证号（完整号自动取后六位），C列班别 */
function roster_students() {
    $tbl = table_auto(dirname(__FILE__) . '/name.xls');
    $out = array();
    foreach ($tbl as $row) {
        $name = isset($row[0]) ? trim($row[0]) : '';
        $id   = isset($row[1]) ? preg_replace('/\s+/', '', trim($row[1])) : '';
        if ($name === '' || $id === '') continue;
        $last6 = strlen($id) > 6 ? substr($id, -6) : $id;
        // 班别：兼容写在 C 列或 D 列（取第 3 列起第一个非空值）
        $cls = '';
        for ($ci = 2; $ci < count($row); $ci++) {
            if (trim($row[$ci]) !== '') { $cls = trim($row[$ci]); break; }
        }
        $out[] = array('name' => $name, 'last6' => $last6, 'full' => $id,
                       'class_name' => $cls);
    }
    return $out;
}

/** 所有班别（name.xls 的 C 列，去重排序） */
function roster_class_list() {
    $out = array();
    foreach (roster_students() as $s) {
        $c = trim($s['class_name']);
        if ($c !== '' && !in_array($c, $out, true)) $out[] = $c;
    }
    sort($out);
    return $out;
}

/** 取中文姓名第一个字作姓氏 */
function _surname($name) {
    if (function_exists('mb_substr')) return mb_substr($name, 0, 1, 'UTF-8');
    return substr($name, 0, 3);
}

/** 教师显示名 = 科目 + 姓氏 + 老师；没填科目时为 姓氏+老师 */
function teacher_display($name, $subject) {
    return trim($subject) . _surname(trim($name)) . '老师';
}

/** 教师名单：A列姓名(=登录用户名)，B列密码，C列科目 */
function roster_teachers() {
    $tbl = table_auto(dirname(__FILE__) . '/js.xls');
    $out = array();
    foreach ($tbl as $row) {
        $name = isset($row[0]) ? trim($row[0]) : '';
        $pwd  = isset($row[1]) ? preg_replace('/\s+/', '', trim($row[1])) : '';
        if ($name === '') continue;
        if ($pwd === '') $pwd = '123456';
        $subject = isset($row[2]) ? trim($row[2]) : '';
        $out[] = array('name' => teacher_display($name, $subject),
                       'username' => $name, 'password' => $pwd, 'subject' => $subject);
    }
    return $out;
}

/**
 * 增量同步名单到数据库：只新增、只更新密码，绝不删除任何账号或业务数据。
 * 目的仅是给业务表提供稳定的 id（作业/成绩/提交按 sid 关联，id 不能变）。
 */
function sync_roster($pdo) {
    $ids = array('students' => array(), 'teachers' => array());
    try {
        $sel = $pdo->prepare("SELECT id,last6 FROM sch_students WHERE name=? LIMIT 1");
        $ins = $pdo->prepare("INSERT INTO sch_students (name,last6,cid) VALUES (?,?,1)");
        $upd = $pdo->prepare("UPDATE sch_students SET last6=? WHERE id=?");
        foreach (roster_students() as $s) {
            $sel->execute(array($s['name'])); $r = $sel->fetch();
            if ($r) {
                $id = intval($r['id']);
                if ($r['last6'] !== $s['last6']) $upd->execute(array($s['last6'], $id));
            } else {
                $ins->execute(array($s['name'], $s['last6']));
                $id = intval($pdo->lastInsertId());
            }
            $ids['students']['s:' . $s['name']] = $id;
        }
        // 同步 C 列班别（列由 upgrade.php 添加；升级前不存在则静默跳过，不影响登录）
        try {
            $chk = $pdo->query("SHOW COLUMNS FROM sch_students LIKE 'class_name'")->fetch();
            if ($chk) {
                $cu = $pdo->prepare("UPDATE sch_students SET class_name=? WHERE name=?");
                foreach (roster_students() as $s)
                    $cu->execute(array($s['class_name'], $s['name']));
            }
        } catch (Exception $ignore) {}
        $tsel = $pdo->prepare("SELECT id,pwd,name FROM sch_teachers WHERE username=? LIMIT 1");
        $tins = $pdo->prepare("INSERT INTO sch_teachers (username,pwd,name) VALUES (?,?,?)");
        $tupd = $pdo->prepare("UPDATE sch_teachers SET pwd=?,name=? WHERE id=?");
        foreach (roster_teachers() as $t) {
            $tsel->execute(array($t['username'])); $r = $tsel->fetch();
            if ($r) {
                $id = intval($r['id']);
                if ($r['pwd'] !== $t['password'] || $r['name'] !== $t['name'])
                    $tupd->execute(array($t['password'], $t['name'], $id));
            } else {
                $tins->execute(array($t['username'], $t['password'], $t['name']));
                $id = intval($pdo->lastInsertId());
            }
            $ids['teachers']['t:' . $t['username']] = $id;
        }
    } catch (Exception $e) {
        // 同步失败不影响回退登录，静默忽略
    }
    return $ids;
}
