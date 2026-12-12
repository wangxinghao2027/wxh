<?php
// schoolapi/db.php —— 数据库连接（阿贝云虚拟主机）
// MySQL 5.1.33，用 utf8（不支持 utf8mb4），PDO 参数绑定防注入
function db() {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $host = 'localhost';
    $dbname = 'sfydb_6309768';
    $user = 'sfydb_6309768';
    $pass = '20140227ABCabc!';
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $user, $pass,
        array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
              PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $pdo->exec("SET NAMES utf8");
    return $pdo;
}
