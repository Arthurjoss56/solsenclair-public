<?php
declare(strict_types=1);
// Installé uniquement lors de la préparation OVH. Aucun accès public en lecture.
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
function terminer(int $code): void {
    http_response_code($code);
    echo json_encode(['ok'=>$code===201]);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') terminer(405);
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://solsenclair.fr') terminer(403);
if (trim(strtolower(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') terminer(415);
$raw = file_get_contents('php://input',false,null,0,4097);
if ($raw===false || strlen($raw)>4096) terminer(413);
$data = json_decode($raw,true,5);
$pages = ["P08","P03","P04","P16","P05","P43","P02","P17","P48","P07","P52","P06","P22","P09","P10","P14","P21","P23","P11","P24","P12","P13","P25","P27","P18","P53","P29","P32","P51","P54","P55","P56","P57","P58"];
if (!is_array($data) || !in_array($data['code']??null,$pages,true)
    || !in_array($data['vote']??null,['oui','non'],true)
    || !is_string($data['texte']??'') || !preg_match('/^.{0,400}$/usD',$data['texte']??'')) terminer(422);
$message=$data['vote']==='non'?trim($data['texte']??''):'';
$message=preg_replace('/[[:cntrl:]]+/u',' ',$message);
try {
    umask(0077);
    $parent=dirname(__DIR__);
    $dir=$parent.'/.solsenclair-retours';
    if (!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) terminer(503);
    if (is_link($dir)||realpath($dir)!==$dir) terminer(503);
    if (file_put_contents($dir.'/.htaccess',"Require all denied\n",LOCK_EX)===false) terminer(503);
    $db = new PDO('sqlite:'.$dir.'/retours.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=3000');
    $db->exec('CREATE TABLE IF NOT EXISTS avis (date_utc INTEGER, code TEXT, vote TEXT, texte TEXT)');
    $db->exec('CREATE TABLE IF NOT EXISTS frein (cle TEXT PRIMARY KEY, heure INTEGER, total INTEGER)');
    $db->exec('CREATE TABLE IF NOT EXISTS rotation (heure INTEGER PRIMARY KEY, sel TEXT)');
    $now=time(); $h=intdiv($now,3600);
    $db->exec('BEGIN IMMEDIATE');
    $db->prepare('DELETE FROM avis WHERE date_utc < ?')->execute([$now-90*86400]);
    foreach (['rotation','frein'] as $t) $db->prepare("DELETE FROM $t WHERE heure <> ?")->execute([$h]);
    $db->prepare('INSERT OR IGNORE INTO rotation VALUES(?,?)')->execute([$h,bin2hex(random_bytes(32))]);
    $sel=$db->query('SELECT sel FROM rotation')->fetchColumn();
    $key=hash_hmac('sha256',$_SERVER['REMOTE_ADDR']??'',$sel);
    $db->prepare('INSERT OR IGNORE INTO frein VALUES(?,?,0)')->execute([$key,$h]);
    $stmt=$db->prepare('UPDATE frein SET total=total+1 WHERE cle=? AND total<18');
    $stmt->execute([$key]);
    if ($stmt->rowCount()!==1) { $db->exec('ROLLBACK'); terminer(429); }
    // Contrôle de déploiement via le formulaire. Suppression dans la même transaction.
    $controle = $message === '[Sols en Clair] Test technique sans enregistrement 4.5';
    $db->prepare('INSERT INTO avis VALUES (?,?,?,?)')->execute([$now,$data['code'],$data['vote'],$message]);
    if ($controle) {
        $id = $db->lastInsertId();
        $check = $db->prepare('SELECT texte FROM avis WHERE rowid=?');
        $check->execute([$id]);
        if ($check->fetchColumn() !== $message) throw new RuntimeException();
        $check->closeCursor();
        $remove = $db->prepare('DELETE FROM avis WHERE rowid=?');
        $remove->execute([$id]);
        if ($remove->rowCount() !== 1) throw new RuntimeException();
    }
    $db->exec('COMMIT');
    terminer(201);
} catch (Throwable $e) { terminer(503); }
