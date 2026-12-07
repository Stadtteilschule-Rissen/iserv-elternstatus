<?php
declare(strict_types=1);
// Router for `php -S` (see eltern.service). Read-only view of parent registration status per class.
if (str_starts_with((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/fonts/')) return false; // php -S serves the file
require __DIR__ . '/lib.php';
// systemd LoadCredential copies the root-only /etc/eltern/config.php here.
$cfg = require (getenv('ELTERN_CONFIG') ?: getenv('CREDENTIALS_DIRECTORY') . '/config');
// Debian package: IServ's chkoauthclients writes the client credentials, systemd passes them in as "oauth".
$oauthFile = getenv('CREDENTIALS_DIRECTORY') . '/oauth';
if (is_file($oauthFile)) {
    $oauth = require $oauthFile;
    $cfg += ['client_id' => $oauth['clientId'], 'client_secret' => $oauth['clientSecret']];
}

define('ISERV', rtrim($cfg['iserv_url'], '/'));
define('BASE', rtrim((string)parse_url($cfg['base_url'], PHP_URL_PATH), '/')); // '' (own vhost) or e.g. '/elternstatus'
// Role lists go to Postgres as a JSON array (PDO has no array binding).
$allowedRoles = json_encode($cfg['allowed_roles']);
$studentRoles = json_encode($cfg['student_roles']);
const LABEL = [ // [color class, text] - IServ uses no emoji, so a colored dot + short text
    'registered' => ['full', 'registriert'],
    'open' => ['partial', 'Code offen'],
    'expired' => ['none', 'Code abgelaufen'],
    'none' => ['none', 'kein Code'],
];

header("Content-Security-Policy: frame-ancestors " . ISERV . "; default-src 'none'; style-src 'unsafe-inline'; font-src 'self'; script-src 'unsafe-inline'; form-action 'self'");
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

session_name('ELTERNSESS');
session_set_cookie_params(['lifetime' => 0, 'path' => BASE . '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
session_start();

$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (BASE !== '' && str_starts_with($path, BASE)) $path = substr($path, strlen(BASE)) ?: '/';
$redirectUri = $cfg['base_url'] . '/callback';

function db(array $cfg): PDO
{
    static $pdo;
    $pw = $cfg['db_password'] ?? null; // none = Debian package: peer auth over the socket as system user elternstatus
    return $pdo ??= new PDO(
        'pgsql:host=' . ($pw === null ? '/run/postgresql' : '127.0.0.1')
            . ";dbname=iserv;options='-c default_transaction_read_only=on -c statement_timeout=10000'",
        $cfg['db_user'] ?? 'iserv_readonly', $pw,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
}

function http(string $url, array $opts): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, $opts + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($body === false || $code !== 200) fail(502, 'IServ-Anmeldung fehlgeschlagen.');
    return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
}

function fail(int $code, string $msg): never
{
    http_response_code($code);
    echo '<!doctype html><meta charset="utf-8"><p>' . htmlspecialchars($msg) . '</p>';
    exit;
}

function b64url(string $raw): string
{
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

// --- OAuth callback --------------------------------------------------------
if ($path === '/callback') {
    $state = $_SESSION['oauth_state'] ?? null;
    unset($_SESSION['oauth_state']);
    if (!$state || !hash_equals($state, (string)($_GET['state'] ?? '')) || empty($_GET['code'])) {
        fail(400, 'Ungültige Anmeldung. Bitte Seite neu laden.');
    }
    $token = http(ISERV . '/iserv/auth/public/token', [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query([ // IServ only supports client_secret_post
            'client_id' => $cfg['client_id'],
            'client_secret' => $cfg['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $_GET['code'],
            'redirect_uri' => $redirectUri,
            'code_verifier' => $_SESSION['pkce'] ?? '',
        ]),
    ]);
    unset($_SESSION['pkce']);
    $info = http(ISERV . '/iserv/auth/userinfo', [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token['access_token']]]);

    $st = db($cfg)->prepare('select u.id from idm_user u where u."user" = ? and u.deleted is null
        and exists (select 1 from idm_user_role ur join idm_role r on r.id = ur.role_id
                    where ur.user_id = u.id and r.name in (select json_array_elements_text(?::json)))');
    $st->execute([(string)($info['preferred_username'] ?? ''), $allowedRoles]);
    $uid = $st->fetchColumn();
    if (!$uid) fail(403, 'Diese Seite ist nur für Lehrkräfte.');

    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$uid;
    header('Location: ' . BASE . '/');
    exit;
}

// --- Not logged in: start OAuth (silent if the IServ session exists) -------
if (empty($_SESSION['uid'])) {
    $_SESSION['oauth_state'] = b64url(random_bytes(24));
    $_SESSION['pkce'] = b64url(random_bytes(48));
    header('Location: ' . ISERV . '/iserv/auth/auth?' . http_build_query([
        'response_type' => 'code',
        'client_id' => $cfg['client_id'],
        'redirect_uri' => $redirectUri,
        'scope' => 'openid profile',
        'state' => $_SESSION['oauth_state'],
        'code_challenge' => b64url(hash('sha256', $_SESSION['pkce'], true)),
        'code_challenge_method' => 'S256',
    ]));
    exit;
}

// --- Page -----------------------------------------------------------------
$uid = $_SESSION['uid'];
$st = db($cfg)->prepare("select id, name, owner_id = ? as mine from idm_group
    where deleted is null and name ~ ?
      -- hide classes without any linked parent accounts (gy has none yet)
      and exists (select 1 from idm_user_group ug join idm_user_relation rel
                  on rel.user_id_to = ug.user_id and rel.type = 'parent_of' where ug.group_id = idm_group.id)
    order by (regexp_match(name, '[0-9]+'))[1]::int nulls last, name");
$st->execute([$uid, $cfg['class_regex']]);
$classes = $st->fetchAll();
if (!$classes) fail(500, 'Keine Klassen gefunden.');

$ids = array_map('intval', array_column($classes, 'id'));
$pick = static fn($v) => in_array((int)$v, $ids, true) ? (int)$v : null;
$gid = $pick($_GET['c'] ?? null)
    ?? $pick($_COOKIE['eltern_class'] ?? null)
    ?? (int)(array_values(array_filter($classes, fn($c) => $c['mine']))[0]['id'] ?? $ids[0]);
setcookie('eltern_class', (string)$gid, ['expires' => time() + 180 * 86400, 'path' => BASE . '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);

$st = db($cfg)->prepare("select s.id as sid, s.lastname || ', ' || s.firstname as student,
        p.id as pid, p.firstname || ' ' || p.lastname as parent, p.last_login,
        coalesce((select json_agg(json_build_object('state', c.state, 'expires', c.expires_at))
                  from idm_user_registration_code c where c.user_id = p.id), '[]') as codes
    from idm_user_group ug
    join idm_user s on s.id = ug.user_id and s.deleted is null
    left join idm_user_relation rel on rel.user_id_to = s.id and rel.type = 'parent_of'
    left join idm_user p on p.id = rel.user_id_from and p.deleted is null
    where ug.group_id = ?
      and exists (select 1 from idm_user_role ur join idm_role r on r.id = ur.role_id
                  where ur.user_id = s.id and r.name in (select json_array_elements_text(?::json)))
    order by s.lastname, s.firstname, p.lastname");
$st->execute([$gid, $studentRoles]);

$now = new DateTimeImmutable();
$students = [];
foreach ($st as $r) {
    $students[$r['sid']] ??= ['name' => $r['student'], 'parents' => []];
    if ($r['pid'] !== null) {
        $students[$r['sid']]['parents'][] = [
            'name' => $r['parent'],
            'status' => parentStatus(json_decode($r['codes'], true), $r['last_login'], $now),
        ];
    }
}
foreach ($students as &$s) {
    $s['n'] = count($s['parents']);
    $s['reg'] = count(array_filter($s['parents'], fn($p) => $p['status'] === 'registered'));
    $s['group'] = studentGroup(array_column($s['parents'], 'status'));
}
unset($s);
const GROUP_ORDER = ['noparent' => 0, 'none' => 1, 'partial' => 2, 'full' => 3];
// Whom to chase first: no linked parent, nobody registered, partly registered, done.
uasort($students, fn($a, $b) => GROUP_ORDER[$a['group']] <=> GROUP_ORDER[$b['group']] ?: strcmp($a['name'], $b['name']));
$total = count($students);
$cnt = array_count_values(array_column($students, 'group')) + ['noparent' => 0, 'none' => 0, 'partial' => 0, 'full' => 0];
$pct = static fn($n) => $total ? round(100 * $n / $total, 1) : 0;
$h = static fn($v) => htmlspecialchars((string)$v);
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>Elternaccounts</title>
<style>
  @font-face { font-family: "Source Sans Pro"; font-weight: 400; src: url(<?= BASE ?>/fonts/SourceSansPro-Regular.woff2) format("woff2"); }
  @font-face { font-family: "Source Sans Pro"; font-weight: 600 700; src: url(<?= BASE ?>/fonts/SourceSansPro-Semibold.woff2) format("woff2"); }
  :root {
    --bg: #f2f2f2; --content: #fff; --text: #1a1a1a; --muted: #666; --border: #e6e6e6;
    --brand: #0062b3; --success: #4abf40; --warning: #ffc219; --danger: #d92638; --track: #d9d9d9;
  }
  @media (prefers-color-scheme: dark) {
    :root { --bg: #0d0d0d; --content: #1a1a1a; --text: #fff; --muted: #999; --border: #404040;
      --brand: #66baff; --success: #2d7326; --warning: #fab700; --danger: #c32232; --track: #404040; }
  }
  * { box-sizing: border-box; }
  body { margin: 0; padding: 16px; background: var(--bg); color: var(--text);
    font: 16px/1.25 "Source Sans Pro", "Open Sans", Arial, sans-serif; }
  .panel { background: var(--content); box-shadow: 0 1px 1px rgba(0,0,0,.05); margin-bottom: 20px; max-width: 760px; }
  .panel-heading { padding: 16px 16px 0; display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; }
  .panel-title { font-size: 18px; font-weight: 600; margin: 0; }
  .panel-body { padding: 16px; }
  form { display: flex; gap: 8px; align-items: center; }
  .form-control { font: inherit; color: var(--text); background: var(--content); border: 1px solid var(--border); border-radius: 4px;
    box-shadow: inset 0 1px 1px rgba(0,0,0,.075); height: 38px; padding: 0 8px; min-width: 160px; }
  .form-control:focus { outline: 2px solid var(--brand); outline-offset: -1px; }
  .progress { display: flex; height: 20px; border-radius: 4px; overflow: hidden; background: var(--track); box-shadow: inset 0 1px 2px rgba(0,0,0,.1); }
  .progress > div { box-shadow: inset 0 -1px 0 rgba(0,0,0,.15); }
  .sum { margin: 10px 0 0; display: flex; flex-wrap: wrap; gap: 4px 16px; color: var(--muted); font-size: 14px; }
  .sum strong { color: var(--text); }
  .dot { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; }
  .label { display: inline-block; border-radius: .25em; font-size: 75%; font-weight: 700; line-height: 1; padding: .2em .6em .3em; white-space: nowrap; color: #fff; }
  .full { background: var(--success); } .partial { background: var(--warning); color: #1a1a1a; } .none, .noparent { background: var(--danger); }
  .s { padding: 10px 16px; border-top: 1px solid var(--border); }
  .head { display: flex; justify-content: space-between; align-items: center; gap: 12px; font-weight: 600; }
  .p { display: flex; justify-content: space-between; gap: 12px; font-size: 14px; color: var(--muted); padding: 4px 0 0 16px; }
  .p .t { white-space: nowrap; }
  .empty { padding: 16px; color: var(--muted); }
  @media (max-width: 480px) { body { padding: 0; } .panel-heading form { width: 100%; } .form-control { flex: 1; } }
</style>
</head>
<body>
<div class="panel">
  <div class="panel-heading">
    <h1 class="panel-title">Elternaccounts</h1>
    <form method="get">
      <label for="c">Klasse</label>
      <select class="form-control" id="c" name="c" onchange="this.form.submit()">
        <?php foreach ($cfg['class_groups'] ?: ['' => null] as $pre => $label): ?>
          <?php if ($label !== null): ?><optgroup label="<?= $h($label) ?>"><?php endif ?>
            <?php foreach ($classes as $c) if (str_starts_with($c['name'], (string)$pre)): ?>
              <option value="<?= $h($c['id']) ?>"<?= (int)$c['id'] === $gid ? ' selected' : '' ?>><?= $h($c['name']) ?><?= $c['mine'] ? ' (meine)' : '' ?></option>
            <?php endif ?>
          <?php if ($label !== null): ?></optgroup><?php endif ?>
        <?php endforeach ?>
      </select>
      <noscript><button class="form-control">Anzeigen</button></noscript>
    </form>
  </div>
  <div class="panel-body">
    <div class="progress" role="img" aria-label="<?= $cnt['full'] ?> vollständig, <?= $cnt['partial'] ?> teilweise registriert von <?= $total ?>">
      <div class="full" style="width: <?= $pct($cnt['full']) ?>%"></div><div class="partial" style="width: <?= $pct($cnt['partial']) ?>%"></div>
    </div>
    <p class="sum">
      <span><span class="dot full"></span><strong><?= $cnt['full'] ?></strong> alle Eltern registriert</span>
      <span><span class="dot partial"></span><strong><?= $cnt['partial'] ?></strong> teilweise</span>
      <span><span class="dot none"></span><strong><?= $cnt['none'] + $cnt['noparent'] ?></strong> niemand<?= $cnt['noparent'] ? ' (davon ' . $cnt['noparent'] . ' ohne Elternkonto)' : '' ?></span>
    </p>
  </div>
  <?php foreach ($students as $s): ?>
    <div class="s">
      <div class="head"><span><?= $h($s['name']) ?></span>
        <span class="label <?= $s['group'] ?>"><?= $s['n'] ? $s['reg'] . ' / ' . $s['n'] : 'kein Elternkonto' ?></span></div>
      <?php foreach ($s['parents'] as $p): [$cls, $text] = LABEL[$p['status']]; ?>
        <div class="p"><span><?= $h($p['name']) ?></span><span class="t"><span class="dot <?= $cls ?>"></span><?= $h($text) ?></span></div>
      <?php endforeach ?>
    </div>
  <?php endforeach ?>
  <?php if (!$total): ?><div class="empty">Keine Schüler:innen in dieser Klasse.</div><?php endif ?>
</div>
</body>
</html>
