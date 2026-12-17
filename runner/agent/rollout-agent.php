<?php
/*
 * Arsika Rollout Manager: hosting agent (https://github.com/RRBillanivo/arsika-rollout-manager, MIT license).
 *
 * The dashboard generates this file for one site. Put it into the folder of the website (a file manager, FTP: the
 * hosting, or a virtual machine where you may only drop files), open it in the browser and click "Connect". From then
 * on the runner of the dashboard installs the site's versions here without a terminal: it uploads the release in
 * pieces, this file unpacks it next to the live files, runs the database changes of the release (Laravel: php artisan
 * migrate, inside PHP), swaps the files and keeps the previous version for a rollback.
 *
 *   <website folder>/                  live files of the current version + this file
 *   ../.rollout-agent-<site>/          (or .rollout-agent-<site>-<random>/ inside the website folder when the parent
 *       state.php                      cannot be used) releases, uploads, backups in progress; state.php holds the secret
 *       releases/<version>/            a release that is not live (the previous one, for a rollback); Laravel: the
 *                                      application of every release, only its public/ goes into the website folder
 *       releases/_pre_rollout/         the files that were live before the first installation
 *       shared/                        Laravel: .env and storage/ of the site
 *       run/                           Laravel Rust: the script that keeps the program running, its log
 *
 * Every request except the page shown in the browser must be signed with the site's secret (HMAC-SHA256 over method,
 * path, timestamp, a one-time nonce and the body). The key written into this file only works once, to connect; the
 * secret is derived from it on both sides and never travels, so plain http (e.g. a local IP address) is possible too.
 * When the clock of this server is more than 5 minutes off, this file answers a request signed with the right key with
 * its own time, proven with that key, and the runner signs with that time from then on (the same the other way round).
 * Delete this file to disconnect the site.
 */

const RA_VERSION = '1.7.1';
const RA_SITE = '__RA_SITE__';
const RA_DASHBOARD = '__RA_DASHBOARD__';
const RA_PAIRING_KEY = '__RA_PAIRING_KEY__';
const RA_WINDOW = 300;                  // seconds a signed request stays valid (hosting clocks drift a little)
const RA_BUDGET = 20;                   // seconds of work per request; longer work continues in the next request
const RA_PRE = '_pre_rollout';
const RA_PROGRAM = "\x7fELF";          // how a compiled Linux program starts (Laravel Rust)
const RA_POLL_SPAN = 50;               // seconds of one round of calls to the dashboard; the next round is a new request
const RA_POLL_WAIT = 20;               // seconds the dashboard may hold one call while there is nothing to do

error_reporting(E_ALL);
if (function_exists('ini_set')) {                       // hostings disable functions (aaPanel: putenv, symlink, exec ...)
    ini_set('display_errors', '0');
}
$GLOBALS['ra_limit'] = (int)ini_get('max_execution_time');            // as the hosting set it, before the line below
if (function_exists('set_time_limit')) {
    @set_time_limit(120);
}
$GLOBALS['ra_start'] = microtime(true);

final class RaError extends Exception
{
    public $status;
    public $name;
    public $fields;

    public function __construct(int $status, string $name, string $message, array $fields = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->name = $name;
        $this->fields = $fields;
    }
}

final class RaRaw
{
    public $bytes;

    public function __construct(string $bytes)
    {
        $this->bytes = $bytes;
    }
}

// ------------------------------------------------------------------ basics

function ra_is_template(): bool
{
    return strncmp(RA_PAIRING_KEY, '__RA_', 5) === 0;
}

function ra_left(): bool
{
    $max = (int)ini_get('max_execution_time');
    $budget = $max > 0 ? min(RA_BUDGET, max(5, (int)($max * 0.6))) : RA_BUDGET;
    return microtime(true) < $GLOBALS['ra_start'] + $budget;
}

function ra_site(): string
{
    return __DIR__;
}

function ra_self(): string
{
    return basename(__FILE__);
}

function ra_exists(string $path): bool
{
    return file_exists($path) || is_link($path);
}

/**
 * The data folder: above the website folder when it can be used there; otherwise inside the website folder with a
 * random name (nginx does not read .htaccess, so the name must not be guessable) and an .htaccess that denies access.
 */
function ra_data(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $name = '.rollout-agent-' . RA_SITE;
    $outside = dirname(__DIR__) . '/' . $name;
    $hidden = glob(__DIR__ . '/' . $name . '-*', GLOB_ONLYDIR) ?: [];
    if ($hidden) {
        return $dir = $hidden[0];
    }
    $random = __DIR__ . '/' . $name . '-' . bin2hex(random_bytes(8));
    if (@is_dir(__DIR__ . '/' . $name)) {                          // agent 1.4.0 used a name that can be guessed
        return $dir = @rename(__DIR__ . '/' . $name, $random) ? $random : __DIR__ . '/' . $name;
    }
    if (@is_dir($outside) || ra_outside_usable($outside)) {
        return $dir = $outside;
    }
    if (!@mkdir($random, 0711, true) && !is_dir($random)) {
        throw new RaError(500, 'data_dir', 'cannot create a data folder in ' . __DIR__);
    }
    $deny = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
    @file_put_contents($random . '/.htaccess', $deny);
    @file_put_contents($random . '/index.html', '');
    return $dir = $random;
}

/** The folder above the website is used when it is writable and on the same file system (renames must work). */
function ra_outside_usable(string $outside): bool
{
    if (!@is_writable(dirname($outside)) || !@mkdir($outside, 0711)) {
        return false;
    }
    $probe = $outside . '/probe-' . bin2hex(random_bytes(4));
    $back = __DIR__ . '/.rollout-probe-' . bin2hex(random_bytes(4));
    $ok = @file_put_contents($probe, 'x') !== false && @rename($probe, $back) && @rename($back, $probe);
    @unlink($probe);
    @unlink($back);
    if (!$ok) {
        @rmdir($outside);
    }
    return $ok;
}

function ra_dir(string $sub): string
{
    $dir = ra_data() . '/' . $sub;
    if (!is_dir($dir) && !@mkdir($dir, $sub === 'shared' ? 0711 : 0700, true) && !is_dir($dir)) {
        throw new RaError(500, 'data_dir', 'cannot create ' . $dir);
    }
    return $dir;
}

/** A path of the site: "@shared/..." is in the data folder (Laravel: .env, storage/), anything else in the website folder. */
function ra_path(string $rel): string
{
    $rel = ra_rel($rel);
    if (strncmp($rel, '@shared/', 8) === 0) {
        return ra_dir('shared') . '/' . ra_rel(substr($rel, 8));
    }
    return __DIR__ . '/' . $rel;
}

/** For reading: before a Laravel website is adopted, its .env and storage/ are still in the website folder. */
function ra_existing_path(string $rel): string
{
    $path = ra_path($rel);
    if (!ra_exists($path) && strncmp(ra_rel($rel), '@shared/', 8) === 0 && ra_exists(__DIR__ . '/' . substr(ra_rel($rel), 8))) {
        return __DIR__ . '/' . substr(ra_rel($rel), 8);
    }
    return $path;
}

/** Replace a file in one step (a reader never sees half of it). */
function ra_write_file(string $path, string $content, int $mode = 0644): void
{
    if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true) && !is_dir(dirname($path))) {
        throw new RaError(500, 'write', 'cannot create ' . dirname($path));
    }
    $tmp = dirname($path) . '/.rollout-tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
        throw new RaError(500, 'write', 'cannot write ' . $path);
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RaError(500, 'write', 'cannot replace ' . $path);
    }
}

function ra_disabled(string $function): bool
{
    return !function_exists($function) || in_array($function, array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
}

function ra_clip(string $text, int $limit = 65536): string
{
    return strlen($text) > $limit ? "…\n" . substr($text, -$limit) : $text;
}

function ra_load(): array
{
    $raw = @file_get_contents(ra_data() . '/state.php');
    if ($raw === false) {
        return [];
    }
    $data = json_decode((string)substr($raw, (int)strpos($raw, "\n") + 1), true);
    return is_array($data) ? $data : [];
}

function ra_save(array $state): void
{
    $file = ra_data() . '/state.php';
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, "<?php exit; ?>\n" . json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX) === false) {
        throw new RaError(500, 'state', 'cannot write ' . $file);
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        throw new RaError(500, 'state', 'cannot replace ' . $file);
    }
}

/** A relative path inside a folder: no leading slash, no "..", no backslash. */
function ra_rel(string $path, string $what = 'path'): string
{
    $path = trim(str_replace('\\', '/', $path));
    $path = trim($path, '/');
    if ($path === '' || $path === '.' || strpos($path, "\0") !== false || preg_match('#(^|/)\.\.?(/|$)#', $path) || preg_match('#^[A-Za-z]:#', $path)) {
        throw new RaError(422, 'bad_path', 'not a relative ' . $what . ': ' . $path);
    }
    return $path;
}

function ra_sub(string $target): string
{
    $target = trim(str_replace('\\', '/', $target), '/');
    return $target === '' || $target === '.' ? '' : ra_rel($target, 'folder');
}

function ra_version(string $version): string
{
    if ($version === RA_PRE || preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/', $version)) {
        return $version;
    }
    throw new RaError(422, 'bad_version', 'invalid version: ' . $version);
}

function ra_list(string $dir): array
{
    $names = @scandir($dir);
    return $names === false ? [] : array_values(array_diff($names, ['.', '..']));
}

/** Delete a file or folder tree; false when the time of this request ran out (call again). */
function ra_delete(string $path): bool
{
    if (is_link($path) || is_file($path)) {
        if (!is_link($path)) {                                       // chmod would change what the link points to
            @chmod($path, 0644);
        }
        if (!@unlink($path) && !(is_link($path) && @rmdir($path)) && ra_exists($path)) {       // Windows: a link to a folder
            throw new RaError(500, 'delete', 'cannot delete ' . $path);
        }
        return true;
    }
    if (!is_dir($path)) {
        return true;
    }
    foreach (ra_list($path) as $name) {
        if (!ra_left()) {
            return false;
        }
        if (!ra_delete($path . '/' . $name)) {
            return false;
        }
    }
    if (!@rmdir($path) && is_dir($path)) {
        throw new RaError(500, 'delete', 'cannot delete ' . $path);
    }
    return true;
}

function ra_bytes(string $value): int
{
    $value = trim($value);
    $unit = strtolower(substr($value, -1));
    $number = (int)$value;
    return $unit === 'g' ? $number << 30 : ($unit === 'm' ? $number << 20 : ($unit === 'k' ? $number << 10 : $number));
}

function ra_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/' . ra_self()), PHP_URL_PATH);
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $path;
}

// ------------------------------------------------------------------ requests

/** $request: uri (path and query as signed), ts, nonce and signature of a request of the runner. */
function ra_auth(array &$state, string $action, string $body, array $request): string
{
    $now = time();
    $failures = array_values(array_filter($state['failures'] ?? [], function ($t) use ($now) { return $t > $now - 600; }));
    if (count($failures) >= 30) {
        throw new RaError(429, 'locked', 'too many invalid requests: try again in 10 minutes');
    }
    $ts = (int)($request['ts'] ?? 0);
    $nonce = (string)($request['nonce'] ?? '');
    $signature = (string)($request['signature'] ?? '');
    $message = "POST\n" . (string)($request['uri'] ?? '') . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    $used = null;
    $key = '';
    $secret = (string)($state['secret'] ?? '');
    if (preg_match('/^[0-9a-f]{16,64}$/', $nonce)) {
        if ($secret !== '' && hash_equals(hash_hmac('sha256', $message, $secret), $signature)) {
            list($used, $key) = ['secret', $secret];
        } elseif (in_array($action, ['hello', 'pair'], true) && ra_pairing_open($state)
            && hash_equals(hash_hmac('sha256', $message, RA_PAIRING_KEY), $signature)) {
            list($used, $key) = ['pairing', RA_PAIRING_KEY];
        }
    }
    if ($used === null) {
        $failures[] = $now;
        $state['failures'] = $failures;
        ra_save($state);
        throw new RaError(401, 'bad_signature', 'invalid signature');
    }
    if (abs($now - $ts) > RA_WINDOW) {
        // the right key, another clock (e.g. a virtual machine whose clock runs in local time): the runner signs again
        // with the time of this server, which the proof shows to come from this file (not counted as an invalid request)
        throw new RaError(401, 'clock', 'the clocks of this hosting and of the dashboard differ by ' . ra_span($now - $ts)[1],
            ['time' => $now, 'proof' => ra_clock_proof($key, $now, $nonce)]);
    }
    $nonces = array_filter($state['nonces'] ?? [], function ($t) use ($now) { return $t > $now - 2 * RA_WINDOW; });
    if (isset($nonces[$nonce])) {
        throw new RaError(401, 'replayed', 'request already used');
    }
    $nonces[$nonce] = $now;
    $state['nonces'] = $nonces;
    $state['failures'] = $failures;
    return $used;
}

/** A proof of this server's time: HMAC with the key that signed the refused message, over the time and its nonce. */
function ra_clock_proof(string $key, int $time, string $nonce): string
{
    return hash_hmac('sha256', "arsika-rollout-manager clock\n" . $time . "\n" . $nonce, $key);
}

/** How far apart two clocks are, for people. -> [Indonesian, English] */
function ra_span(int $seconds): array
{
    $minutes = (int)round(abs($seconds) / 60);
    if ($minutes < 90) {
        return [$minutes . ' menit', $minutes . ' minutes'];
    }
    $hours = rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.');
    return [$hours . ' jam', $hours . ' hours'];
}

/** Seconds to add to this server's clock for the dashboard's time (learned from the dashboard; 0 on most hostings). */
function ra_clock(): int
{
    if (!isset($GLOBALS['ra_clock'])) {
        $GLOBALS['ra_clock'] = 0;
        try {
            $GLOBALS['ra_clock'] = (int)@file_get_contents(ra_data() . '/clock');
        } catch (Throwable $ignored) {
        }
    }
    return $GLOBALS['ra_clock'];
}

/**
 * The dashboard refused a call signed with the right key because the clocks differ, and told its time, proven with that
 * key and the call's nonce (an answer that is not proven changes nothing). From now on the calls carry its time.
 */
function ra_clock_learn(array $doc, string $key, string $nonce): bool
{
    $error = $doc['error'] ?? null;
    $time = $error['fields']['time'] ?? null;
    if (!is_array($error) || ($error['code'] ?? '') !== 'clock' || !is_int($time)
        || !hash_equals(ra_clock_proof($key, $time, $nonce), (string)($error['fields']['proof'] ?? ''))) {
        return false;
    }
    $GLOBALS['ra_clock'] = $time - time();
    try {
        ra_write_file(ra_data() . '/clock', (string)$GLOBALS['ra_clock'], 0600);
    } catch (Throwable $ignored) {
    }
    return true;
}

/** The key in this file connects once; a new file (new key) may connect again (whoever uploads it controls the hosting). */
function ra_pairing_open(array $state): bool
{
    return !ra_is_template() && (string)($state['pairing_hash'] ?? '') !== hash('sha256', RA_PAIRING_KEY);
}

function ra_json($document): string
{
    return (string)json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** The answer to the runner: to the HTTP request, or (a request taken from the dashboard, ra_poll) back to the dashboard. */
function ra_send(int $status, array $document): void
{
    if (!empty($GLOBALS['ra_pulled'])) {
        ra_poll_answer(['nonce' => $GLOBALS['ra_pulled'], 'status' => $status, 'type' => 'application/json; charset=utf-8',
                        'body' => ra_json($document)]);
        $GLOBALS['ra_pulled'] = '';
        return;
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo ra_json($document);
}

function ra_info(array $state): array
{
    $pdo = class_exists('PDO') ? PDO::getAvailableDrivers() : [];
    return [
        'agent' => RA_VERSION, 'site' => RA_SITE, 'php' => PHP_VERSION, 'paired' => (string)($state['secret'] ?? '') !== '',
        'mode' => (string)($state['pull']['mode'] ?? ''), 'calls_out' => ra_calls_out(),
        'site_dir' => __DIR__, 'file' => ra_self(), 'data_dir' => ra_data(), 'data_outside' => strpos(ra_data(), __DIR__ . '/') !== 0,
        'writable' => is_writable(__DIR__), 'zip' => class_exists('ZipArchive'), 'zlib' => function_exists('gzopen'),
        'pdo' => array_values($pdo), 'max_execution_time' => (int)ini_get('max_execution_time'),
        'memory_limit' => (string)ini_get('memory_limit'), 'post_max_size' => ra_bytes((string)ini_get('post_max_size')),
        'disk_free' => function_exists('disk_free_space') ? @disk_free_space(__DIR__) : null,
        'dashboard' => RA_DASHBOARD, 'web_server' => substr((string)($_SERVER['SERVER_SOFTWARE'] ?? ''), 0, 80),
        'symlink' => !ra_disabled('symlink'),
    ];
}

// ------------------------------------------------------------------ status

function ra_protected(array $extra): array
{
    $names = ['.well-known', 'cgi-bin', '.user.ini', 'error_log', ra_self(), basename(ra_data())];
    foreach ($extra as $name) {
        $name = trim((string)$name, '/');
        if ($name !== '' && strpos($name, '/') === false) {
            $names[] = $name;
        }
    }
    return array_values(array_unique($names));
}

/** Live entries that a new release replaces (not protected, not shared at the top level). */
function ra_live(array $protect, array $shared, ?string $releaseRoot): array
{
    $top = [];
    foreach ($shared as $path) {
        if (strpos($path, '/') === false) {
            $top[] = $path;
        }
    }
    $names = [];
    foreach (ra_list(__DIR__) as $name) {
        if (in_array($name, $protect, true) || in_array($name, $top, true) || strncmp($name, '.rollout-', 9) === 0) {
            continue;
        }
        if (is_dir(__DIR__ . '/' . $name) && (glob(__DIR__ . '/' . $name . '/rollout-agent-*.php') ?: glob(__DIR__ . '/' . $name . '/.rollout-agent-*'))) {
            continue;                       // the folder of another website with its own agent (e.g. a subdomain)
        }
        if ($name === '.htaccess' && ($releaseRoot === null || !is_file($releaseRoot . '/.htaccess'))) {
            continue;                       // kept unless the release brings its own
        }
        $names[] = $name;
    }
    return $names;
}

function ra_releases(array $state): array
{
    $found = [];
    foreach (ra_list(ra_dir('releases')) as $name) {
        if ($name === RA_PRE || substr($name, -4) === '.tmp' || !is_dir(ra_data() . '/releases/' . $name)) {
            continue;
        }
        $info = $state['releases'][$name] ?? [];
        $found[] = ['version' => $name, 'installed_at' => $info['extracted_at'] ?? '', 'activated_at' => $info['activated_at'] ?? null,
                    'sha256' => $info['sha256'] ?? null];
    }
    if (!empty($state['current']) && !in_array($state['current'], array_column($found, 'version'), true)) {
        $info = $state['releases'][$state['current']] ?? [];
        $found[] = ['version' => $state['current'], 'installed_at' => $info['extracted_at'] ?? '', 'activated_at' => $info['activated_at'] ?? null,
                    'sha256' => $info['sha256'] ?? null];
    }
    return $found;
}

function ra_status(array &$state, array $p): array
{
    $shared = ra_rel_list($p['shared'] ?? []);
    return ra_info($state) + [
        'current' => $state['current'] ?? null, 'previous' => $state['previous'] ?? null, 'releases' => ra_releases($state),
        'pre_rollout' => is_dir(ra_data() . '/releases/' . RA_PRE) && ra_list(ra_data() . '/releases/' . RA_PRE) !== [],
        'live' => count(ra_live(ra_protected($p['protect'] ?? []), $shared, null)), 'journal' => !empty($state['journal']),
        'migrations' => $state['migrations'] ?? (object)[],
        'env' => !empty($p['env_file']) && is_file(ra_path((string)$p['env_file'])),
    ] + (empty($p['rust']) ? [] : ['rust' => ra_rust_state($state)]);
}

function ra_rel_list($items): array
{
    $list = [];
    foreach (is_array($items) ? $items : [] as $item) {
        $list[] = ra_rel((string)$item);
    }
    return $list;
}

// ------------------------------------------------------------------ connecting

/** The secret is derived from the one-time key of this file, as the runner does: it never travels (plain http is safe). */
function ra_pair(array &$state, array $p): array
{
    $salt = (string)($p['salt'] ?? '');
    if (!preg_match('/^[0-9a-f]{64}$/', $salt)) {
        throw new RaError(422, 'bad_salt', 'the salt must be 64 hex characters (a runner older than this agent: update it)');
    }
    $state['secret'] = hash_hmac('sha256', "arsika-rollout-manager pair\n" . $salt, RA_PAIRING_KEY);
    $state['pairing_hash'] = hash('sha256', RA_PAIRING_KEY);
    $state['paired_at'] = gmdate('c');
    $state['nonces'] = [];
    // taken from the dashboard: the runner cannot open this address, so this file keeps calling the dashboard
    $state['pull'] = ['mode' => !empty($GLOBALS['ra_pulled']) ? 'pull' : 'direct'] + ($state['pull'] ?? []);
    return ra_info($state);
}

function ra_forget(array &$state, array $p): array
{
    $state['secret'] = '';
    return ['paired' => false];
}

// ------------------------------------------------------------------ uploads and releases

function ra_upload_name(string $name): string
{
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/', $name)) {
        throw new RaError(422, 'bad_name', 'invalid file name');
    }
    return $name;
}

function ra_upload(array &$state, array $p, string $body): array
{
    $name = ra_upload_name((string)($p['name'] ?? ''));
    $offset = max(0, (int)($p['offset'] ?? 0));
    $file = ra_dir('uploads') . '/' . $name . '.part';
    $handle = @fopen($file, 'c+b');
    if ($handle === false) {
        throw new RaError(500, 'upload', 'cannot write ' . $file);
    }
    $size = (int)fstat($handle)['size'];
    if ($offset > $size) {
        fclose($handle);
        throw new RaError(409, 'offset', 'offset ' . $offset . ' is past the uploaded size ' . $size);
    }
    ftruncate($handle, $offset);
    fseek($handle, $offset);
    fwrite($handle, $body);
    fclose($handle);
    clearstatcache(true, $file);
    return ['size' => filesize($file)];
}

/** The uploaded zip is complete and unchanged; its entries are checked before anything is extracted. */
function ra_finish_upload(array &$state, array $p): array
{
    $name = ra_upload_name((string)($p['name'] ?? ''));
    $part = ra_dir('uploads') . '/' . $name . '.part';
    $file = ra_dir('uploads') . '/' . $name;
    if (!is_file($part) && is_file($file)) {
        $part = $file;
    }
    clearstatcache(true, $part);
    if (!is_file($part) || filesize($part) !== (int)($p['size'] ?? -1) || !hash_equals((string)($p['sha256'] ?? ''), hash_file('sha256', $part))) {
        throw new RaError(422, 'damaged', 'the uploaded file is incomplete or damaged: upload it again');
    }
    if ($part !== $file && !@rename($part, $file)) {
        throw new RaError(500, 'upload', 'cannot rename the upload');
    }
    $entries = 0;
    if (substr($name, -4) === '.zip') {
        $strip = ra_zip_check($file);
        $state['uploads'][$name] = ['sha256' => $p['sha256'], 'strip' => $strip];
        $zip = new ZipArchive();
        $zip->open($file);
        $entries = $zip->numFiles;
        $zip->close();
    }
    return ['entries' => $entries];
}

/** Unsafe entries refuse the archive; a single top folder (GitHub source archives) is stripped. -> prefix */
function ra_zip_check(string $file): string
{
    if (!class_exists('ZipArchive')) {
        throw new RaError(500, 'no_zip', 'the PHP extension zip (ZipArchive) is not enabled on this hosting');
    }
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) {
        throw new RaError(422, 'bad_zip', 'not a zip archive');
    }
    $tops = [];
    $nested = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        $clean = str_replace('\\', '/', $name);
        if ($clean === '' || $clean[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $clean) || preg_match('#^[A-Za-z]:#', $clean)) {
            $zip->close();
            throw new RaError(422, 'unsafe', 'unsafe path in the archive: ' . $name);
        }
        $parts = explode('/', trim($clean, '/'));
        $tops[$parts[0]] = true;
        $nested = $nested || count($parts) > 1;
    }
    $zip->close();
    if (count($tops) === 1 && $nested) {
        $top = array_keys($tops)[0] . '/';
        return $top;
    }
    return '';
}

function ra_extract(array &$state, array $p): array
{
    $name = ra_upload_name((string)($p['name'] ?? ''));
    $version = ra_version((string)($p['version'] ?? ''));
    $file = ra_dir('uploads') . '/' . $name;
    $strip = (string)($state['uploads'][$name]['strip'] ?? '');
    $start = max(0, (int)($p['start'] ?? 0));
    $dest = ra_dir('releases') . '/' . $version . '.tmp';
    if ($start === 0 && ra_exists($dest) && !ra_delete($dest)) {
        return ['next' => 0, 'done' => false];
    }
    $zip = new ZipArchive();
    if (!is_file($file) || $zip->open($file) !== true) {
        throw new RaError(404, 'no_upload', 'the release archive is not on the hosting: upload it again');
    }
    $total = $zip->numFiles;
    $skipped = (int)($state['extract'][$version]['links'] ?? 0);
    for ($i = $start; $i < $total; $i++) {
        if (!ra_left()) {
            $zip->close();
            $state['extract'][$version] = ['links' => $skipped];
            return ['next' => $i, 'total' => $total, 'done' => false];
        }
        $entry = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        if ($strip !== '' && strncmp($entry, $strip, strlen($strip)) === 0) {
            $entry = substr($entry, strlen($strip));
        }
        if (trim($entry, '/') === '') {
            continue;
        }
        $target = $dest . '/' . ra_rel($entry);
        if (substr($entry, -1) === '/') {
            @mkdir($target, 0755, true);
            continue;
        }
        $mode = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX) {
            $mode = ($attributes >> 16) & 0xFFFF;
        }
        if (($mode & 0xF000) === 0xA000) {
            $skipped++;                                              // links are not created on a hosting
            continue;
        }
        if (!is_dir(dirname($target))) {
            @mkdir(dirname($target), 0755, true);
        }
        $in = $zip->getStream((string)$zip->getNameIndex($i));
        $out = @fopen($target, 'wb');
        if ($in === false || $out === false) {
            $zip->close();
            throw new RaError(500, 'extract', 'cannot extract ' . $entry);
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        @chmod($target, ($mode & 0777) ? (($mode & 0111) ? 0755 : 0644) : 0644);
    }
    $zip->close();
    $final = ra_data() . '/releases/' . $version;
    if (ra_exists($final) && !ra_delete($final)) {
        return ['next' => $total, 'total' => $total, 'done' => false];
    }
    if (!@rename($dest, $final)) {
        throw new RaError(500, 'extract', 'cannot move the release into place');
    }
    @unlink($file);
    $state['releases'][$version] = ['extracted_at' => gmdate('c'), 'sha256' => $state['uploads'][$name]['sha256'] ?? null];
    unset($state['uploads'][$name], $state['extract'][$version]);
    return ['next' => $total, 'total' => $total, 'done' => true, 'links_skipped' => $skipped];
}

// ------------------------------------------------------------------ switching

/** Panel lines of .htaccess (cPanel's PHP version handler) are kept when a release brings its own .htaccess. */
function ra_panel_lines(string $file): string
{
    $text = (string)@file_get_contents($file);
    return preg_match_all('/^# (?:php -- )?BEGIN cPanel-generated.*?^# (?:php -- )?END cPanel-generated[^\n]*\n?/ms', $text, $m) ? implode('', $m[0]) : '';
}

function ra_activate(array &$state, array $p): array
{
    $version = ra_version((string)($p['version'] ?? ''));
    $sub = ra_sub((string)($p['docroot_target'] ?? '.'));
    $shared = ra_rel_list($p['shared'] ?? []);
    $protect = ra_protected($p['protect'] ?? []);
    $releases = ra_dir('releases');
    $current = $state['current'] ?? null;
    if ($current === $version) {
        throw new RaError(409, 'current', $version . ' is already live');
    }
    $root = $version === RA_PRE ? $releases . '/' . RA_PRE : $releases . '/' . $version . ($sub === '' ? '' : '/' . $sub);
    if (!is_dir($root)) {
        throw new RaError(404, 'no_release', is_dir($releases . '/' . $version) ? 'the folder ' . $sub . ' is not in release ' . $version
            : 'release ' . $version . ' is not on the hosting');
    }
    $live = ra_live($protect, $shared, $root);
    $from = $current !== null ? $current : (count($live) ? RA_PRE : null);
    $fromRoot = $from === null ? null : ($from === RA_PRE ? $releases . '/' . RA_PRE : $releases . '/' . $from . ($sub === '' ? '' : '/' . $sub));
    $moves = [];
    $storage = ra_data() . '/shared/storage';
    if (!empty($p['laravel']) && !is_dir($storage) && is_dir(__DIR__ . '/storage') && !is_link(__DIR__ . '/storage')) {
        $moves[] = ['move', __DIR__ . '/storage', $storage];          // the data of the adopted Laravel website stays with it
    }
    $incoming = ra_list($root);                                     // top-level names that go live
    foreach ($shared as $path) {                                    // data that stays: into the new tree before the swap
        if (ra_exists(__DIR__ . '/' . $path)) {
            if (ra_exists($root . '/' . $path)) {
                $moves[] = ['drop', $root . '/' . $path];
            }
            $moves[] = ['move', __DIR__ . '/' . $path, $root . '/' . $path];
            $top = explode('/', $path)[0];
            if (!in_array($top, $incoming, true)) {
                $incoming[] = $top;
            }
        }
    }
    foreach ($live as $name) {
        if ($fromRoot !== null && ra_exists($fromRoot . '/' . $name)) {
            throw new RaError(409, 'conflict', $fromRoot . '/' . $name . ' exists already');
        }
        $moves[] = ['move', __DIR__ . '/' . $name, $fromRoot . '/' . $name];
    }
    foreach ($incoming as $name) {
        if (in_array($name, $protect, true) || strncmp($name, '.rollout-', 9) === 0) {
            $moves[] = ['drop', $root . '/' . $name];                // never replaces this file, its data or panel files
            continue;
        }
        $moves[] = ['move', $root . '/' . $name, __DIR__ . '/' . $name];
    }
    $state['journal'] = ['from' => $from, 'to' => $version, 'moves' => $moves, 'done' => 0,
                         'panel' => is_file($root . '/.htaccess') ? ra_panel_lines(__DIR__ . '/.htaccess') : ''];
    ra_save($state);
    ra_journal($state);
    return ['current' => $state['current'] ?? null, 'previous' => $from, 'moved' => count($moves)];
}

/** Carry out (or finish, after an interrupted request) the moves of a switch. */
function ra_journal(array &$state): void
{
    $journal = $state['journal'] ?? null;
    if (!is_array($journal)) {
        return;
    }
    $moves = $journal['moves'];
    for ($i = (int)$journal['done']; $i < count($moves); $i++) {
        $move = $moves[$i];
        if ($move[0] === 'drop') {
            if (!ra_delete($move[1])) {
                $state['journal']['done'] = $i;
                ra_save($state);
                throw new RaError(503, 'busy', 'still switching: try again');
            }
        } elseif (ra_exists($move[1])) {
            if (!is_dir(dirname($move[2]))) {
                @mkdir(dirname($move[2]), 0755, true);
            }
            if (!@rename($move[1], $move[2])) {
                throw new RaError(500, 'switch', 'cannot move ' . $move[1]);
            }
        }
        $state['journal']['done'] = $i + 1;
        ra_save($state);
    }
    if ($journal['panel'] !== '' && is_file(__DIR__ . '/.htaccess')) {
        $text = (string)file_get_contents(__DIR__ . '/.htaccess');
        if (strpos($text, trim($journal['panel'])) === false) {
            file_put_contents(__DIR__ . '/.htaccess', $journal['panel'] . $text);
        }
    }
    $to = $journal['to'];
    $state['current'] = $to === RA_PRE ? null : $to;
    $state['previous'] = $journal['from'];
    if ($to !== RA_PRE) {
        $state['releases'][$to]['activated_at'] = gmdate('c');
    }
    unset($state['journal']);
    ra_save($state);
}

function ra_delete_release(array &$state, array $p): array
{
    $version = ra_version((string)($p['version'] ?? ''));
    if ($version === ($state['current'] ?? null)) {
        throw new RaError(409, 'current', 'the live release cannot be deleted');
    }
    $done = ra_delete(ra_dir('releases') . '/' . $version);
    if ($done) {
        unset($state['releases'][$version]);
        if (($state['previous'] ?? null) === $version) {
            $state['previous'] = null;
        }
    }
    return ['done' => $done];
}

// ------------------------------------------------------------------ database

function ra_env(string $file): array
{
    $values = [];
    $text = (string)@file_get_contents($file);
    if (substr($file, -4) === '.php') {                            // wp-config.php and similar: define('DB_NAME', '...')
        preg_match_all('/define\(\s*[\'"](DB_NAME|DB_USER|DB_PASSWORD|DB_HOST)[\'"]\s*,\s*[\'"]((?:[^\'"\\\\]|\\\\.)*)[\'"]\s*\)/', $text, $m, PREG_SET_ORDER);
        $map = ['DB_NAME' => 'DB_DATABASE', 'DB_USER' => 'DB_USERNAME', 'DB_PASSWORD' => 'DB_PASSWORD', 'DB_HOST' => 'DB_HOST'];
        foreach ($m as $match) {
            $values[$map[$match[1]]] = stripslashes($match[2]);
        }
        return $values;
    }
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        if (strncmp($line, 'export ', 7) === 0) {
            $line = ltrim(substr($line, 7));
        }
        list($key, $value) = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) {
            continue;
        }
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = $value[0] === '"' ? str_replace(['\\n', '\\"', '\\\\'], ["\n", '"', '\\'], substr($value, 1, -1)) : substr($value, 1, -1);
        } elseif (($hash = strpos($value, ' #')) !== false) {
            $value = rtrim(substr($value, 0, $hash));
        }
        $values[$key] = $value;
    }
    return $values;
}

function ra_first(array $env, array $keys): string
{
    foreach ($keys as $key) {
        if (isset($env[$key]) && $env[$key] !== '') {
            return (string)$env[$key];
        }
    }
    return '';
}

/** -> [driver mysql|pgsql|sqlite, PDO dsn, user, password, name] or null (no database) */
function ra_db(string $envFile, string $engine): ?array
{
    if ($engine === 'none' || $envFile === '') {
        return null;
    }
    $path = ra_existing_path($envFile);
    if (!is_file($path)) {
        throw new RaError(422, 'no_env', 'the file ' . $envFile . ' with the database settings is not on the hosting');
    }
    $env = ra_env($path);
    $url = (string)($env['DATABASE_URL'] ?? '');
    if (strpos($url, '://') !== false) {
        $u = parse_url($url);
        $scheme = strtolower(explode('+', (string)($u['scheme'] ?? ''))[0]);
        $driver = in_array($scheme, ['mysql', 'mysql2', 'mariadb'], true) ? 'mysql' : (in_array($scheme, ['postgres', 'postgresql', 'pgsql'], true) ? 'pgsql' : ($scheme === 'sqlite' ? 'sqlite' : ''));
        $name = rawurldecode(ltrim((string)($u['path'] ?? ''), '/'));
        $settings = [$driver, (string)($u['host'] ?? 'localhost'), (string)($u['port'] ?? ''), $name, rawurldecode((string)($u['user'] ?? '')), rawurldecode((string)($u['pass'] ?? ''))];
    } else {
        $connection = strtolower((string)($env['DB_CONNECTION'] ?? ''));
        $name = ra_first($env, ['DB_DATABASE', 'DB_NAME', 'MYSQL_DATABASE', 'MARIADB_DATABASE', 'POSTGRES_DB']);
        $driver = in_array($connection, ['mysql', 'mariadb'], true) ? 'mysql' : (in_array($connection, ['pgsql', 'postgres', 'postgresql'], true) ? 'pgsql'
            : ($connection === 'sqlite' ? 'sqlite' : ($connection === '' ? 'mysql' : '')));
        $settings = [$driver, ra_first($env, ['DB_HOST']) ?: 'localhost', ra_first($env, ['DB_PORT']), $name,
                     ra_first($env, ['DB_USERNAME', 'DB_USER', 'MYSQL_USER', 'MARIADB_USER', 'POSTGRES_USER']),
                     ra_first($env, ['DB_PASSWORD', 'DB_PASS', 'MYSQL_PASSWORD', 'MARIADB_PASSWORD', 'POSTGRES_PASSWORD'])];
    }
    list($driver, $host, $port, $name, $user, $password) = $settings;
    if ($engine === 'mysql' || $engine === 'postgres') {
        $driver = $engine === 'mysql' ? 'mysql' : 'pgsql';
    }
    if ($name === '' || $driver === '') {
        if ($engine === 'auto') {
            return null;
        }
        throw new RaError(422, 'no_database', 'no database settings in ' . $envFile);
    }
    if ($driver === 'sqlite') {
        $file = $name[0] === '/' || preg_match('#^[A-Za-z]:[\/]#', $name) ? $name : __DIR__ . '/' . $name;
        return ['sqlite', 'sqlite:' . $file, null, null, $name];
    }
    if ($driver === 'mysql') {
        $socket = '';
        if (strpos($host, ':') !== false) {
            list($host, $rest) = explode(':', $host, 2);
            if (ctype_digit($rest)) {
                $port = $rest;
            } else {
                $socket = $rest;
            }
        }
        $dsn = 'mysql:' . ($socket !== '' ? 'unix_socket=' . $socket : 'host=' . $host . ($port !== '' ? ';port=' . $port : '')) . ';dbname=' . $name . ';charset=utf8mb4';
        return ['mysql', $dsn, $user, $password, $name];
    }
    return ['pgsql', 'pgsql:host=' . $host . ($port !== '' ? ';port=' . $port : '') . ';dbname=' . $name, $user, $password, $name];
}

function ra_pdo(array $db): PDO
{
    if (!in_array($db[0], PDO::getAvailableDrivers(), true)) {
        throw new RaError(500, 'no_driver', 'the PHP extension pdo_' . $db[0] . ' is not enabled on this hosting');
    }
    try {
        return new PDO($db[1], $db[2], $db[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
    } catch (PDOException $e) {
        throw new RaError(422, 'db_connect', 'the database cannot be reached: ' . substr($e->getMessage(), 0, 200));
    }
}

/** Statements of a migration file: one statement ends with ";" at the end of a line; "--" lines are comments. */
function ra_statements(string $sql): array
{
    $list = [];
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $chunk) {
        $chunk = trim((string)preg_replace('/^\s*--.*$/m', '', $chunk));
        if ($chunk !== '') {
            $list[] = $chunk;
        }
    }
    return $list;
}

function ra_migration_files(string $version, string $dir): array
{
    $folder = ra_data() . '/releases/' . ra_version($version) . '/' . ra_rel($dir, 'migrations folder');
    $files = [];
    foreach (ra_list($folder) as $name) {
        if (substr($name, -4) === '.sql' && is_file($folder . '/' . $name)) {
            $files[$name] = $folder . '/' . $name;
        }
    }
    uksort($files, 'strnatcmp');
    return $files;
}

function ra_migrate(array &$state, array $p): array
{
    $mode = (string)($p['mode'] ?? 'auto');
    $files = ra_migration_files((string)($p['version'] ?? ''), (string)($p['dir'] ?? 'database/migrations'));
    $applied = $state['migrations'] ?? [];
    $pending = array_diff_key($files, $applied);
    $done = [];
    $pdo = null;
    foreach ($pending as $name => $path) {
        if (!ra_left()) {
            return ['done' => false, 'applied' => $done];
        }
        $sql = (string)file_get_contents($path);
        if ($mode === 'auto') {
            if ($pdo === null) {
                $db = ra_db((string)($p['env_file'] ?? ''), (string)($p['engine'] ?? 'auto'));
                if ($db === null) {
                    throw new RaError(422, 'no_database', 'the release has database changes, but the site has no database settings (environment file)');
                }
                $pdo = ra_pdo($db);
            }
            $transaction = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql';   // MySQL commits every DDL statement anyway
            try {
                if ($transaction) {
                    $pdo->beginTransaction();
                }
                foreach (ra_statements($sql) as $statement) {
                    $pdo->exec($statement);
                }
                if ($transaction) {
                    $pdo->commit();
                }
            } catch (PDOException $e) {
                if ($transaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw new RaError(422, 'migration_failed', $name . ': ' . substr($e->getMessage(), 0, 300));
            }
        }
        $state['migrations'][$name] = ['sha256' => hash('sha256', $sql), 'at' => gmdate('c'), 'mode' => $mode === 'auto' ? 'auto' : 'manual'];
        ra_save($state);
        $done[] = $name;
    }
    return ['done' => true, 'applied' => $done];
}

// ------------------------------------------------------------------ backups (database dump and files, in steps)

function ra_tables(PDO $pdo, string $driver): array
{
    if ($driver === 'sqlite') {
        return $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    }
    return $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
}

function ra_quote_name(string $name, string $driver): string
{
    return $driver === 'mysql' ? '`' . str_replace('`', '``', $name) . '`' : '"' . str_replace('"', '""', $name) . '"';
}

/** One statement of a dump: "-- len N" and N bytes, so values with line breaks or semicolons restore safely. */
function ra_dump_write($gz, string $statement): void
{
    gzwrite($gz, '-- len ' . strlen($statement) . "\n" . $statement . "\n");
}

function ra_dump_step(array &$job, array $db): bool
{
    $pdo = ra_pdo($db);
    $driver = $db[0];
    $gz = gzopen($job['dir'] . '/database.sql.gz', 'ab6');
    if (!isset($job['tables'])) {
        $job['tables'] = ra_tables($pdo, $driver);
        $job['t'] = 0;
        $job['offset'] = -1;
        gzwrite($gz, "-- Arsika Rollout Manager hosting agent: dump of " . $db[4] . ' (' . $driver . ', ' . gmdate('c') . ")\n");
        if ($driver === 'mysql') {
            ra_dump_write($gz, 'SET NAMES utf8mb4;');
            ra_dump_write($gz, 'SET FOREIGN_KEY_CHECKS=0;');
        }
    }
    while ($job['t'] < count($job['tables'])) {
        $table = $job['tables'][$job['t']];
        $quoted = ra_quote_name($table, $driver);
        if ($job['offset'] < 0) {
            if ($driver === 'sqlite') {
                $create = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($table))->fetchColumn();
            } else {
                $create = (string)$pdo->query('SHOW CREATE TABLE ' . $quoted)->fetch(PDO::FETCH_NUM)[1];
            }
            ra_dump_write($gz, 'DROP TABLE IF EXISTS ' . $quoted . ';');
            ra_dump_write($gz, $create . ';');
            $job['offset'] = 0;
        }
        while (true) {
            if (!ra_left()) {
                gzclose($gz);
                return false;
            }
            $rows = $pdo->query('SELECT * FROM ' . $quoted . ' LIMIT 200 OFFSET ' . (int)$job['offset'])->fetchAll(PDO::FETCH_NUM);
            if (!$rows) {
                break;
            }
            $values = [];
            foreach ($rows as $row) {
                $values[] = '(' . implode(',', array_map(function ($v) use ($pdo) { return $v === null ? 'NULL' : $pdo->quote((string)$v); }, $row)) . ')';
            }
            ra_dump_write($gz, 'INSERT INTO ' . $quoted . ' VALUES ' . implode(',', $values) . ';');
            $job['offset'] += count($rows);
        }
        $job['t']++;
        $job['offset'] = -1;
    }
    if ($driver === 'mysql') {
        ra_dump_write($gz, 'SET FOREIGN_KEY_CHECKS=1;');
    }
    gzclose($gz);
    return true;
}

function ra_files_list(array $paths, array $exclude): array
{
    $files = [];
    foreach ($paths as $path) {
        $full = ra_existing_path($path);
        if (is_file($full)) {
            $files[] = $path;
        } elseif (is_dir($full)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($full, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                if ($item->isFile()) {
                    $files[] = $path . '/' . substr(str_replace('\\', '/', $item->getPathname()), strlen(str_replace('\\', '/', $full)) + 1);
                }
            }
        }
    }
    return array_values(array_filter($files, function ($file) use ($exclude) {
        foreach ($exclude as $e) {
            if ($file === $e || strncmp($file, rtrim($e, '/') . '/', strlen(rtrim($e, '/')) + 1) === 0) {
                return false;
            }
        }
        return true;
    }));
}

function ra_backup(array &$state, array $p): array
{
    $id = (string)($p['id'] ?? '');
    if (!preg_match('/^[0-9A-Za-z][0-9A-Za-z._+-]{0,100}$/', $id)) {
        throw new RaError(422, 'bad_id', 'invalid backup id');
    }
    $job = $state['backup'] ?? null;
    if (!is_array($job) || $job['id'] !== $id) {
        $dir = ra_dir('backups') . '/' . $id . '-' . bin2hex(random_bytes(8));      // not guessable inside a public folder
        @mkdir($dir, 0700, true);
        $db = ra_db((string)($p['env_file'] ?? ''), (string)($p['engine'] ?? 'auto'));
        $paths = array_values(array_filter(ra_rel_list($p['paths'] ?? []), function ($path) { return ra_exists(ra_existing_path($path)); }));
        $job = ['id' => $id, 'dir' => $dir, 'db' => $db !== null && $db[0] !== 'pgsql', 'db_skipped' => $db !== null && $db[0] === 'pgsql',
                'files' => ra_files_list($paths, ra_rel_list($p['exclude'] ?? [])), 'f' => 0, 'paths' => $paths, 'stage' => 'db'];
        $state['backup'] = $job;
        ra_save($state);
    }
    if ($job['stage'] === 'db') {
        if ($job['db']) {
            $finished = ra_dump_step($job, ra_db((string)($p['env_file'] ?? ''), (string)($p['engine'] ?? 'auto')));
            $state['backup'] = $job;
            if (!$finished) {
                return ['done' => false, 'stage' => 'database'];
            }
        }
        $job['stage'] = 'files';
    }
    if ($job['stage'] === 'files' && $job['files']) {
        $zip = new ZipArchive();
        if ($zip->open($job['dir'] . '/files.zip', ZipArchive::CREATE) !== true) {
            throw new RaError(500, 'zip', 'cannot write the files archive');
        }
        while ($job['f'] < count($job['files'])) {
            if (!ra_left()) {
                break;
            }
            $file = $job['files'][$job['f']];
            $zip->addFile(ra_existing_path($file), $file);
            $job['f']++;
        }
        $zip->close();
        $state['backup'] = $job;
        if ($job['f'] < count($job['files'])) {
            return ['done' => false, 'stage' => 'files', 'files' => $job['f'] . '/' . count($job['files'])];
        }
    }
    $parts = [];
    foreach (['database.sql.gz' => 'database', 'files.zip' => 'files'] as $file => $kind) {
        if (is_file($job['dir'] . '/' . $file)) {
            $parts[] = ['kind' => $kind, 'file' => $file, 'path' => substr($job['dir'], strlen(ra_data()) + 1) . '/' . $file,
                        'size' => filesize($job['dir'] . '/' . $file), 'sha256' => hash_file('sha256', $job['dir'] . '/' . $file)];
        }
    }
    unset($state['backup']);
    return ['done' => true, 'parts' => $parts, 'paths' => $job['paths'], 'db_skipped' => $job['db_skipped'],
            'folder' => substr($job['dir'], strlen(ra_data()) + 1)];
}

function ra_download(array &$state, array $p): RaRaw
{
    $path = ra_rel((string)($p['path'] ?? ''));
    if (strncmp($path, 'backups/', 8) !== 0) {
        throw new RaError(403, 'forbidden', 'only backups can be downloaded');
    }
    $file = ra_data() . '/' . $path;
    if (!is_file($file)) {
        throw new RaError(404, 'not_found', 'not found');
    }
    $handle = fopen($file, 'rb');
    fseek($handle, max(0, (int)($p['offset'] ?? 0)));
    $bytes = (string)fread($handle, min(8 << 20, max(1, (int)($p['length'] ?? (4 << 20)))));
    fclose($handle);
    return new RaRaw($bytes);
}

function ra_clear(array &$state, array $p): array
{
    $path = ra_rel((string)($p['path'] ?? ''));
    if (strncmp($path, 'backups/', 8) !== 0 && strncmp($path, 'replaced/', 9) !== 0 && strncmp($path, 'restore/', 8) !== 0) {
        throw new RaError(403, 'forbidden', 'only backups and restore folders can be removed');
    }
    return ['done' => ra_delete(ra_data() . '/' . $path)];
}

function ra_restore_files(array &$state, array $p): array
{
    $name = ra_upload_name((string)($p['name'] ?? ''));
    $file = ra_dir('uploads') . '/' . $name;
    $staging = ra_dir('restore') . '/' . pathinfo($name, PATHINFO_FILENAME);
    $start = max(0, (int)($p['start'] ?? 0));
    $zip = new ZipArchive();
    if (!is_file($file) || $zip->open($file) !== true) {
        throw new RaError(404, 'no_upload', 'the files of the backup are not on the hosting');
    }
    for ($i = $start; $i < $zip->numFiles; $i++) {
        if (!ra_left()) {
            $zip->close();
            return ['done' => false, 'next' => $i];
        }
        $raw = (string)$zip->getNameIndex($i);
        $entry = ra_rel($raw);
        if (substr($raw, -1) === '/') {
            @mkdir($staging . '/' . $entry, 0755, true);
            continue;
        }
        @mkdir(dirname($staging . '/' . $entry), 0755, true);
        $in = $zip->getStream($raw);
        $out = @fopen($staging . '/' . $entry, 'wb');
        if ($in === false || $out === false) {
            $zip->close();
            throw new RaError(500, 'restore', 'cannot extract ' . $entry);
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
    }
    $zip->close();
    $replaced = 'replaced/' . gmdate('Ymd-His');
    foreach (ra_rel_list($p['paths'] ?? []) as $path) {
        $live = ra_path($path);
        if (ra_exists($live)) {
            @mkdir(dirname(ra_data() . '/' . $replaced . '/' . $path), 0700, true);
            rename($live, ra_data() . '/' . $replaced . '/' . $path);
        }
        if (ra_exists($staging . '/' . $path)) {
            @mkdir(dirname($live), 0755, true);
            rename($staging . '/' . $path, $live);
        }
    }
    ra_delete($staging);
    @unlink($file);
    return ['done' => true, 'replaced' => $replaced];
}

function ra_restore_db(array &$state, array $p): array
{
    $name = ra_upload_name((string)($p['name'] ?? ''));
    $file = ra_dir('uploads') . '/' . $name;
    $db = ra_db((string)($p['env_file'] ?? ''), (string)($p['engine'] ?? 'auto'));
    if ($db === null) {
        throw new RaError(422, 'no_database', 'the site has no database settings to restore the database into');
    }
    $pdo = ra_pdo($db);
    $gz = gzopen($file, 'rb');
    if ($gz === false) {
        throw new RaError(404, 'no_upload', 'the database dump is not on the hosting');
    }
    $offset = max(0, (int)($p['offset'] ?? 0));
    if ($offset > 0) {
        gzseek($gz, $offset);
    }
    try {
        while (($line = gzgets($gz)) !== false) {
            if (strncmp($line, '-- len ', 7) === 0) {
                $length = (int)substr($line, 7);
                $statement = '';
                while (strlen($statement) < $length && !gzeof($gz)) {
                    $statement .= (string)gzread($gz, $length - strlen($statement));
                }
                gzgets($gz);                                            // the line break after the statement
                $pdo->exec(rtrim($statement, "; \n"));
                if (!ra_left()) {
                    $position = gztell($gz);
                    gzclose($gz);
                    return ['done' => false, 'offset' => $position];
                }
            }
        }
    } catch (PDOException $e) {
        gzclose($gz);
        throw new RaError(422, 'restore_failed', 'database restore failed: ' . substr($e->getMessage(), 0, 300));
    }
    gzclose($gz);
    @unlink($file);
    return ['done' => true];
}

// ------------------------------------------------------------------ the agent itself and the .env of the site

/** The runner replaces this file with the agent of its own version (same site, same name; its key is marked as used). */
function ra_self_update(array &$state, array $p): array
{
    $code = (string)($p['code'] ?? '');
    if (strncmp($code, '<?php', 5) !== 0 || strpos($code, "const RA_SITE = '" . RA_SITE . "';") === false
        || !preg_match("/const RA_PAIRING_KEY = '([0-9a-f]{64})';/", $code, $key) || !preg_match("/const RA_VERSION = '([0-9A-Za-z.+-]{1,32})';/", $code, $version)) {
        throw new RaError(422, 'bad_agent', 'this is not an agent file of the site ' . RA_SITE);
    }
    $tmp = __DIR__ . '/.rollout-update-' . bin2hex(random_bytes(4)) . '.php';
    if (@file_put_contents($tmp, $code, LOCK_EX) === false) {
        throw new RaError(500, 'self_update', 'cannot write the new agent next to ' . ra_self());
    }
    @chmod($tmp, @fileperms(__FILE__) & 0777 ?: 0644);
    if (!@rename($tmp, __FILE__)) {
        // Windows keeps a running script open: write it in place instead (the same size check as an upload)
        $written = @file_put_contents(__FILE__, $code, LOCK_EX);
        @unlink($tmp);
        clearstatcache(true, __FILE__);
        if ($written !== strlen($code) || filesize(__FILE__) !== strlen($code)) {
            throw new RaError(500, 'self_update', 'cannot replace ' . ra_self());
        }
    }
    $state['pairing_hash'] = hash('sha256', $key[1]);               // the key of the new file never connects anyone
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(__FILE__, true);
    }
    return ['agent' => $version[1]];
}

function ra_env_read(array &$state, array $p): array
{
    $path = ra_path((string)($p['file'] ?? '.env'));
    if (!is_file($path)) {
        return ['exists' => false, 'content' => ''];
    }
    return ['exists' => true, 'content' => (string)file_get_contents($path, false, null, 0, 262144), 'size' => filesize($path)];
}

/** Write the .env; the previous one is kept in the data folder (the last five). */
function ra_env_write(array &$state, array $p): array
{
    $path = ra_path((string)($p['file'] ?? '.env'));
    $content = (string)($p['content'] ?? '');
    if (strlen($content) > 262144 || strpos($content, "\0") !== false) {
        throw new RaError(422, 'bad_env', 'not a valid .env file');
    }
    if (is_file($path)) {
        $keep = ra_dir('env-previous');
        @copy($path, $keep . '/' . basename($path) . '.' . gmdate('Ymd-His'));
        $old = glob($keep . '/*') ?: [];
        sort($old);
        foreach (array_slice($old, 0, max(0, count($old) - 5)) as $file) {
            @unlink($file);
        }
    }
    ra_write_file($path, $content, 0600);
    return ['written' => true, 'size' => strlen($content)];
}

// ------------------------------------------------------------------ Laravel (only public/ in the website folder)

/** -> [release folder (the application), shared folder (.env), storage folder] */
function ra_laravel_paths(string $version): array
{
    $release = ra_data() . '/releases/' . ra_version($version);
    $shared = ra_dir('shared');
    if (is_dir($shared . '/storage')) {
        $storage = $shared . '/storage';
    } elseif (is_dir(__DIR__ . '/storage') && !is_link(__DIR__ . '/storage') && is_file(__DIR__ . '/artisan')) {
        $storage = __DIR__ . '/storage';                             // an adopted website: its storage/ moves when it switches
    } else {
        $storage = $release . '/storage';
    }
    return [$release, $shared, $storage];
}

function ra_laravel_skeleton(string $storage): void
{
    foreach (['app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'] as $sub) {
        if (!is_dir($storage . '/' . $sub)) {
            @mkdir($storage . '/' . $sub, 0755, true);
        }
    }
}

/** public/index.php of a release: the application, .env and storage/ are outside the website folder. */
function ra_laravel_front(string $release, string $shared, string $version): string
{
    $template = <<<'PHP'
<?php
// Written by Arsika Rollout Manager for release %VERSION%: the application, its .env and storage/ live outside the
// website folder (in the data folder of the site's agent).
define('LARAVEL_START', microtime(true));
$rolloutApp = %APP%;
$rolloutShared = %SHARED%;
$rolloutStorage = is_dir($rolloutShared . '/storage') ? $rolloutShared . '/storage' : $rolloutApp . '/storage';
if (file_exists($maintenance = $rolloutStorage . '/framework/maintenance.php')) {
    require $maintenance;
}
require $rolloutApp . '/vendor/autoload.php';
$app = require_once $rolloutApp . '/bootstrap/app.php';
$app->useEnvironmentPath($rolloutShared);
$app->useStoragePath($rolloutStorage);
if (method_exists($app, 'usePublicPath')) {
    $app->usePublicPath(__DIR__);
} else {
    $app->instance('path.public', __DIR__);
}
if (method_exists($app, 'handleRequest')) {
    $app->handleRequest(Illuminate\Http\Request::capture());
} else {
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request = Illuminate\Http\Request::capture())->send();
    $kernel->terminate($request, $response);
}

PHP;
    return strtr($template, ['%VERSION%' => preg_replace('/[^0-9A-Za-z._+-]/', '', $version), '%APP%' => var_export($release, true),
                             '%SHARED%' => var_export($shared, true)]);
}

/** Before the database changes and the switch: .env (APP_KEY), storage/ and public/index.php of the release. */
function ra_laravel_prepare(array &$state, array $p): array
{
    $version = ra_version((string)($p['version'] ?? ''));
    list($release, $shared) = ra_laravel_paths($version);
    if (!is_file($release . '/artisan') || !is_file($release . '/bootstrap/app.php')) {
        throw new RaError(422, 'not_laravel', 'release ' . $version . ' is not a Laravel application (artisan and bootstrap/app.php are missing)');
    }
    if (!is_file($release . '/vendor/autoload.php')) {
        throw new RaError(422, 'no_vendor', 'release ' . $version . ' has no vendor/ folder');
    }
    // the live release has its public/ in the website folder (deploy again); any other release has it in its folder
    $front = $version === ($state['current'] ?? null) ? __DIR__ . '/index.php' : $release . '/public/index.php';
    $original = is_file($front) ? (string)file_get_contents($front) : '';
    if (strpos($original, 'bootstrap/app.php') === false) {
        throw new RaError(422, 'no_front', 'public/index.php of release ' . $version . ' is not the front controller of Laravel');
    }
    $result = ['data_outside' => strpos(ra_data(), __DIR__ . '/') !== 0];
    $env = $shared . '/.env';
    if (!is_file($env)) {
        if (!empty($p['adopt']) && is_file(__DIR__ . '/.env') && is_file(__DIR__ . '/artisan') && @copy(__DIR__ . '/.env', $env)) {
            @chmod($env, 0600);
            $result['env'] = 'copied';
        } else {
            throw new RaError(422, 'no_env', 'the .env of the site is not set yet: fill it in the dashboard (site page, .env) and deploy again');
        }
    }
    $values = ra_env($env);
    $text = (string)file_get_contents($env);
    if (trim((string)($values['APP_KEY'] ?? '')) === '') {
        $key = 'APP_KEY=base64:' . base64_encode(random_bytes(32));
        $text = preg_match('/^APP_KEY=.*$/m', $text) ? (string)preg_replace('/^APP_KEY=.*$/m', $key, $text, 1) : $key . "\n" . $text;
        ra_write_file($env, $text, 0600);
        $result['app_key'] = 'generated';
    }
    if (strtolower((string)($values['DB_CONNECTION'] ?? '')) === 'sqlite' && trim((string)($values['DB_DATABASE'] ?? '')) === '') {
        $file = $shared . '/database.sqlite';                       // not inside a release: it would be replaced
        if (!is_file($file)) {
            @touch($file);
        }
        $line = 'DB_DATABASE=' . $file;
        $text = preg_match('/^#?\s*DB_DATABASE=.*$/m', $text) ? (string)preg_replace('/^#?\s*DB_DATABASE=.*$/m', $line, $text, 1) : $text . "\n" . $line . "\n";
        ra_write_file($env, $text, 0600);
        $result['sqlite'] = $file;
    }
    if (is_dir($shared . '/storage')) {
        $result['storage'] = 'shared';
    } elseif (!empty($p['adopt']) && is_dir(__DIR__ . '/storage') && !is_link(__DIR__ . '/storage') && is_file(__DIR__ . '/artisan')) {
        $result['storage'] = 'website';
    } elseif (is_dir($release . '/storage') && @rename($release . '/storage', $shared . '/storage')) {
        $result['storage'] = 'seeded';
    } else {
        $result['storage'] = 'created';
    }
    if ($result['storage'] !== 'website') {
        ra_laravel_skeleton($shared . '/storage');
    }
    if (!is_dir($release . '/bootstrap/cache')) {
        @mkdir($release . '/bootstrap/cache', 0755, true);
    }
    ra_write_file($front, ra_laravel_front($release, $shared, $version));
    return $result;
}

/** After a switch: storage/ complete, the public storage link (when links are allowed), compiled views cleared. */
function ra_laravel_finish(array &$state, array $p): array
{
    $shared = ra_dir('shared');
    $result = ['storage_link' => 'exists', 'views_cleared' => 0];
    ra_laravel_skeleton($shared . '/storage');
    $link = __DIR__ . '/storage';
    if (!ra_exists($link) && ($p['link'] ?? true)) {
        $target = $shared . '/storage/app/public';
        if (ra_disabled('symlink')) {
            $result['storage_link'] = 'symlink() is disabled';
        } elseif (@symlink($target, $link)) {
            foreach ([ra_data(), $shared] as $dir) {
                @chmod($dir, 0711);                                  // the web server follows the link
            }
            $result['storage_link'] = 'created';
        } else {
            $result['storage_link'] = 'symlink() failed';
        }
    }
    foreach (glob($shared . '/storage/framework/views/*.php') ?: [] as $file) {
        if (@unlink($file)) {
            $result['views_cleared']++;
        }
    }
    return $result;
}

/** Migrations that the database has run already (Laravel's migrations table). */
function ra_laravel_migrations(array &$state, array $p): array
{
    $db = ra_db((string)($p['env_file'] ?? '@shared/.env'), 'auto');
    if ($db === null) {
        throw new RaError(422, 'no_database', 'no database settings in the .env');
    }
    $pdo = ra_pdo($db);
    try {
        $rows = $pdo->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return ['applied' => [], 'table' => false];
    }
    return ['applied' => array_values(array_map('strval', $rows)), 'table' => true];
}

/** A fatal error or an exit() inside the application still answers with JSON (and the output so far). */
function ra_artisan_guard(): void
{
    if (!empty($GLOBALS['ra_artisan_done'])) {
        return;
    }
    $GLOBALS['ra_artisan_done'] = true;                              // a guard of an earlier command does not answer again
    $error = error_get_last();
    $fatal = $error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
    $output = '';
    while (ob_get_level() > 0) {
        $output = (string)ob_get_clean() . $output;
    }
    if (!headers_sent() || !empty($GLOBALS['ra_pulled'])) {
        ra_send(500, ['ok' => false, 'error' => [
            'code' => $fatal ? 'php_fatal' : 'exited',
            'message' => $fatal ? 'PHP error in the application: ' . $error['message'] . ' (' . basename((string)$error['file']) . ':' . $error['line'] . ')'
                : 'the command ended the PHP request early (exit)',
            'output' => ra_clip($output)]]);
    }
}

/** Run an artisan command of a release inside this PHP request: no terminal, no shell. */
function ra_artisan(array &$state, array $p): array
{
    $version = ra_version((string)($p['version'] ?? ($state['current'] ?? '')));
    $command = trim((string)($p['command'] ?? ''));
    $code = (string)($p['code'] ?? '');                              // tinker --execute: PHP code run in the application
    if ($code !== '' && (strlen($code) > 20000 || strpos($code, "\0") !== false)) {
        throw new RaError(422, 'bad_command', 'invalid code');
    }
    if ($code === '' && ($command === '' || strlen($command) > 1000 || preg_match('/[\r\n\0]/', $command))) {
        throw new RaError(422, 'bad_command', 'invalid artisan command');
    }
    if ($code !== '') {
        $command = 'tinker';
    }
    list($release, $shared, $storage) = ra_laravel_paths($version);
    if (!is_file($release . '/artisan') || !is_file($release . '/vendor/autoload.php')) {
        throw new RaError(422, 'not_laravel', 'release ' . $version . ' is not a Laravel application with vendor/ on the hosting');
    }
    if (!is_file($shared . '/.env')) {
        throw new RaError(422, 'no_env', 'the .env of the site is not set yet: fill it in the dashboard');
    }
    if (!ra_disabled('set_time_limit')) {
        @set_time_limit(max(30, min(3600, (int)($p['timeout'] ?? 300))));
    }
    ra_save($state);                                                 // the application may end the request itself
    // hostings (aaPanel by default) disable putenv(), chdir() and others: Laravel reads $_ENV and $_SERVER as well
    $_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'true';
    if (!ra_disabled('putenv')) {
        @putenv('APP_RUNNING_IN_CONSOLE=true');
    }
    $cwd = ra_disabled('getcwd') ? false : getcwd();
    if ($cwd !== false && !ra_disabled('chdir')) {
        @chdir($release);
    }
    $GLOBALS['ra_artisan_done'] = false;
    register_shutdown_function('ra_artisan_guard');
    ob_start();
    try {
        require_once $release . '/vendor/autoload.php';
        $app = require $release . '/bootstrap/app.php';
        $app->useEnvironmentPath($shared);
        $app->useStoragePath($storage);
        if (method_exists($app, 'usePublicPath')) {
            $app->usePublicPath(__DIR__);
        } else {
            $app->instance('path.public', __DIR__);
        }
        $kernel = $app->make('Illuminate\Contracts\Console\Kernel');
        if ($code !== '') {
            // like tinker --execute, without PsySH: PsySH looks for a terminal (/usr/share/terminfo) and for folders
            // outside the site, which open_basedir (aaPanel) forbids
            $kernel->bootstrap();
            $value = (static function (string $ra_code) {
                return eval($ra_code . "\n;");
            })($code);
            $status = 0;
            if (is_object($value)) {
                $value = get_class($value) . (method_exists($value, 'toJson') ? ' ' . $value->toJson() : '');
            } elseif (!is_scalar($value) && $value !== null) {
                $value = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            }
            $text = $value === null ? '' : "\n= " . (is_string($value) && !is_numeric($value) ? $value : var_export($value, true));
        } else {
            $buffer = new \Symfony\Component\Console\Output\BufferedOutput();
            $line = $command . (preg_match('/(^|\s)(--no-interaction|-n)(\s|$)/', $command) ? '' : ' --no-interaction');
            $status = (int)$kernel->call($line, [], $buffer);
            $text = $buffer->fetch();
        }
    } catch (Throwable $error) {
        $GLOBALS['ra_artisan_done'] = true;
        $stray = (string)ob_get_clean();
        throw new RaError(422, 'artisan_failed', 'php artisan ' . strtok($command, ' ') . ': ' . get_class($error) . ': ' . substr($error->getMessage(), 0, 500)
            . ($stray !== '' ? "\n" . ra_clip($stray, 4000) : ''));
    } finally {
        if ($cwd !== false && !ra_disabled('chdir')) {
            @chdir($cwd);
        }
    }
    $GLOBALS['ra_artisan_done'] = true;
    $stray = (string)ob_get_clean();
    restore_error_handler();
    restore_exception_handler();
    return ['status' => $status, 'output' => ra_clip($stray . $text)];
}

// ------------------------------------------------------------------ Laravel Rust (one program that keeps running)

/**
 * run/run.sh in the data folder: PHP cannot keep a program running (and hostings disable exec), so this script does. A
 * systemd unit starts it (when the runner is on this server), or a scheduled task of the panel every minute. It reads
 * "wanted" (token, version, program) and "task" (id, version, program: the migrations) and answers in "state" and "done".
 */
const RA_KEEPER = <<<'SH'
#!/bin/sh
# Written by Arsika Rollout Manager: keeps the Laravel Rust program of this website running. Started by a systemd unit
# ("keep") or by a scheduled task every minute; a start while it is running already ends at once.
cd "$(dirname "$0")" || exit 1
home=$(cd .. && pwd -P)
now=0 pid="" have="" said="" born=0 next=0 tick=0

beat() { now=$(date +%s); echo "$now" > beat; }

if [ "${1:-}" != keep ]; then
    last=0
    { read -r last < beat; } 2>/dev/null
    age=$(( $(date +%s) - ${last:-0} ))
    [ "$age" -gt -20 ] && [ "$age" -lt 20 ] && exit 0
    nohup sh ./run.sh keep </dev/null >/dev/null 2>&1 &
    exit 0
fi

stop() {                                       # ask the program to end, after 20 seconds make it end
    [ -n "$pid" ] || return 0
    kill "$pid" 2>/dev/null
    n=0
    while kill -0 "$pid" 2>/dev/null && [ "$n" -lt 20 ]; do sleep 1; beat; n=$((n + 1)); done
    kill -9 "$pid" 2>/dev/null
    wait "$pid" 2>/dev/null
    pid=""
}

run() {                                        # version, program, arguments: in the release, with the site's .env and storage/
    cd "$home/releases/$1" || exit 1
    ln -sfn ../../shared/.env .env
    [ -L storage ] || rm -rf storage
    ln -sfn ../../shared/storage storage
    program="./$2"
    shift 2
    SERVER_HOST=127.0.0.1 SERVER_PORT="$port" exec "$program" "$@"
}

echo "$$" > keeper
: > started
beat
{ read -r port < port; } 2>/dev/null
{ read -r pid < pid; } 2>/dev/null                 # left by a script that was killed: only if it is this site's program
case "$(readlink "/proc/${pid:-none}/cwd" 2>/dev/null)" in "$home"/releases/*) stop ;; esac
pid=""
trap 'stop; rm -f beat; exit 0' TERM INT

while :; do
    beat
    owner=""
    { read -r owner < keeper; } 2>/dev/null
    [ "$owner" = "$$" ] || { stop; exit 0; }       # another start took over
    [ run.sh -nt started ] && { stop; exec sh ./run.sh keep; }      # the agent wrote a newer script

    id="" version="" program="" finished=""
    { read -r id version program < task; } 2>/dev/null
    { read -r finished code < done; } 2>/dev/null
    if [ -n "$program" ] && [ "$id" != "$finished" ]; then
        (run "$version" "$program" migrate --force) </dev/null > output 2>&1 &
        job=$!
        while kill -0 "$job" 2>/dev/null; do sleep 1; beat; done
        wait "$job"
        echo "$id $?" > done
    fi

    token="" version="" program=""
    { read -r token version program < wanted; } 2>/dev/null
    if [ "$token" != "$have" ]; then
        stop
        have=$token next=0
    fi
    if [ -n "$pid" ] && ! kill -0 "$pid" 2>/dev/null; then
        wait "$pid"
        echo "$have exited $?" > state
        pid="" next=$((now + 3))
    fi
    if [ -z "$pid" ] && [ -n "$program" ] && [ "$now" -ge "$next" ]; then
        (run "$version" "$program") </dev/null >> log 2>&1 &
        pid=$! born=$now said=""
        echo "$pid" > pid
    fi
    if [ -n "$pid" ] && [ -z "$said" ] && [ "$((now - born))" -ge 2 ]; then
        echo "$have running 0" > state
        said=1
    fi

    if [ "$((tick % 150))" -eq 0 ]; then           # about every 5 minutes
        [ -n "$(find log -size +10240k 2>/dev/null)" ] && { cp log log.old; : > log; }
        url=""
        { read -r url < poll; } 2>/dev/null        # this website calls the dashboard (another network): keep it calling
        [ -n "$url" ] && { curl -ks -m 10 -o /dev/null "$url" 2>/dev/null & }
    fi
    tick=$((tick + 1))
    sleep 2
done
SH;

/** Write a small file of the script's folder only when it changes. */
function ra_rust_file(string $name, string $content): void
{
    $file = ra_dir('run') . '/' . $name;
    if ((string)@file_get_contents($file) !== $content) {
        ra_write_file($file, $content);
    }
}

/** The script with its port, whether it runs, and the line for a scheduled task that starts it. */
function ra_rust_state(array &$state, array $p = []): array
{
    if (empty($state['rust_port'])) {                               // of 127.0.0.1 only; sites start at different places
        $first = abs(crc32(RA_SITE)) % 900;
        for ($i = 0; $i < 900 && empty($state['rust_port']); $i++) {
            $port = 8001 + ($first + $i) % 900;
            $used = ra_disabled('fsockopen') ? false : @fsockopen('127.0.0.1', $port, $errno, $error, 0.5);
            if ($used === false) {
                $state['rust_port'] = $port;
            } else {
                fclose($used);
            }
        }
        if (empty($state['rust_port'])) {
            throw new RaError(500, 'no_port', 'no free port between 8001 and 8900 for the program');
        }
    }
    ra_rust_file('port', $state['rust_port'] . "\n");
    ra_rust_file('poll', ($state['pull']['mode'] ?? '') === 'pull' ? ra_url() . "?poll=run\n" : '');
    ra_rust_file('run.sh', RA_KEEPER . "\n");
    $dir = ra_dir('run');
    $words = function (string $name) use ($dir): array {
        return array_pad(explode(' ', trim((string)@file_get_contents($dir . '/' . $name))), 3, '');
    };
    list($token, $now, $code) = $words('state');
    list($done, $exit) = $words('done');
    $tail = function (string $name) use ($dir): string {
        $size = (int)@filesize($dir . '/' . $name);
        return $size ? (string)@file_get_contents($dir . '/' . $name, false, null, max(0, $size - 6000)) : '';
    };
    $script = $dir . '/run.sh';
    $result = ['alive' => abs(time() - (int)$words('beat')[0]) < 30, 'port' => $state['rust_port'], 'script' => $script,
               // root (a panel's scheduled task) never runs the script itself: it belongs to the user of PHP
               'command' => "F='" . $script . "'; if [ \"\$(id -u)\" = 0 ]; then runuser -u \"\$(ls -ld \"\$F\" | awk '{print \$3}')\" -- sh \"\$F\"; else sh \"\$F\"; fi",
               'token' => $token, 'state' => $now, 'code' => (int)$code, 'done' => $done, 'exit' => (int)$exit, 'data_dir' => ra_data()];
    if (!empty($p['log'])) {
        $result['output'] = $tail('output');
        $result['log'] = $tail('log');
    }
    return $result;
}

/** The one Linux program at the top of a release (cargo build --release: target/release/<name>). */
function ra_rust_program(string $version): string
{
    $release = ra_data() . '/releases/' . $version;
    $found = [];
    foreach (ra_list($release) as $name) {
        if (is_file($release . '/' . $name) && !is_link($release . '/' . $name)
            && (string)@file_get_contents($release . '/' . $name, false, null, 0, strlen(RA_PROGRAM)) === RA_PROGRAM) {
            $found[] = $name;
        }
    }
    if (count($found) !== 1 || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $found[0])) {
        throw new RaError(422, 'no_program', count($found) > 1 ? 'two programs at the top of release ' . $version . ' (' . implode(', ', $found)
            . '): keep only the application\'s' : 'no Linux program at the top of release ' . $version . ': the zip needs the compiled program '
            . '(target/release/<name>) next to public/ and resources/; the source code of a release cannot run');
    }
    @chmod($release . '/' . $found[0], 0755);
    return $found[0];
}

/** Copy a folder; false when the time of this request ran out (call again: what is there already is skipped). */
function ra_copy(string $from, string $to): bool
{
    if (!is_dir($to) && !@mkdir($to, 0755, true) && !is_dir($to)) {
        throw new RaError(500, 'write', 'cannot create ' . $to);
    }
    foreach (ra_list($from) as $name) {
        if (!ra_left()) {
            return false;
        }
        if (is_dir($from . '/' . $name)) {
            if (!ra_copy($from . '/' . $name, $to . '/' . $name)) {
                return false;
            }
        } elseif ((!is_file($to . '/' . $name) || filesize($to . '/' . $name) !== filesize($from . '/' . $name))
            && !@copy($from . '/' . $name, $to . '/' . $name)) {
            throw new RaError(500, 'write', 'cannot write ' . $to . '/' . $name);
        }
    }
    return true;
}

/** index.php of the website: passes every request that is not a file of public/ on to the program on this server. */
function ra_rust_front(int $port, string $version): string
{
    $template = <<<'PHP'
<?php
// Written by Arsika Rollout Manager for release %VERSION%: passes the request on to the Laravel Rust program, which only
// listens on this server. The program, its .env and storage/ are in the data folder of the site's agent.
function rollout_stop($status, $text)
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Retry-After: 5');
    exit('<!doctype html><meta charset="utf-8"><title>' . $status . '</title><p>' . $text . '</p>');
}

/** The fields of $_POST or $_FILES as [name, value], with the names of the form: a[k][m], and a[] in a plain list. */
function rollout_fields($name, $value, array &$fields)
{
    if (!is_array($value)) {
        $fields[] = [$name, (string)$value];
        return;
    }
    $list = array_keys($value) === range(0, count($value) - 1) && !array_filter($value, 'is_array');
    foreach ($value as $key => $item) {
        rollout_fields($name . '[' . ($list ? '' : $key) . ']', $item, $fields);
    }
}

$uri = (string)$_SERVER['REQUEST_URI'];
$method = (string)$_SERVER['REQUEST_METHOD'];
if ($uri === '' || $uri[0] !== '/' || !preg_match('/^[A-Z]+$/', $method)) {
    rollout_stop(400, 'Bad request');
}
$secure = !in_array(strtolower((string)($_SERVER['HTTPS'] ?? '')), ['', 'off'], true)
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';        // behind a CDN or another proxy
$host = (string)($_SERVER['HTTP_HOST'] ?? '');
$through = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
$headers = ['Host: ' . $host, 'Expect:', 'X-Forwarded-Host: ' . $host, 'X-Forwarded-Proto: ' . ($secure ? 'https' : 'http'),
            'X-Forwarded-For: ' . ($through === '' ? '' : $through . ', ') . ($_SERVER['REMOTE_ADDR'] ?? '')];
$own = ['HOST', 'EXPECT', 'CONNECTION', 'KEEP_ALIVE', 'PROXY_CONNECTION', 'TE', 'TRAILER', 'TRANSFER_ENCODING', 'UPGRADE',
        'CONTENT_LENGTH', 'CONTENT_TYPE', 'FORWARDED', 'PROXY'];
foreach ($_SERVER as $key => $value) {
    $name = substr($key, 5);
    if (strncmp($key, 'HTTP_', 5) === 0 && !in_array($name, $own, true) && strncmp($name, 'X_FORWARDED_', 12) !== 0) {
        $headers[] = str_replace('_', '-', $name) . ': ' . $value;
    }
}
if (!isset($_SERVER['HTTP_AUTHORIZATION']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $headers[] = 'Authorization: ' . $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}

$type = (string)($_SERVER['CONTENT_TYPE'] ?? '');
$body = fopen('php://temp', 'w+b');
if ($method === 'POST' && stripos($type, 'multipart/form-data') === 0) {      // PHP has read the form: write it again
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 1024) {
        rollout_stop(413, 'The upload is larger than PHP allows (post_max_size).');
    }
    $boundary = 'rollout-' . bin2hex(random_bytes(16));
    $type = 'multipart/form-data; boundary=' . $boundary;
    $quote = function ($text) {
        return '"' . str_replace(['"', "\r", "\n"], ['%22', '%0D', '%0A'], $text) . '"';
    };
    $fields = [];
    foreach ($_POST as $name => $value) {
        rollout_fields($name, $value, $fields);
    }
    foreach ($fields as $field) {
        fwrite($body, '--' . $boundary . "\r\nContent-Disposition: form-data; name=" . $quote($field[0]) . "\r\n\r\n" . $field[1] . "\r\n");
    }
    foreach ($_FILES as $name => $file) {
        $parts = ['tmp_name' => [], 'name' => [], 'type' => [], 'error' => []];
        foreach ($parts as $part => $none) {
            rollout_fields($name, $file[$part], $parts[$part]);
        }
        foreach ($parts['tmp_name'] as $i => $field) {
            $error = (int)$parts['error'][$i][1];
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                rollout_stop(413, 'The file is larger than PHP allows (upload_max_filesize).');
            }
            $upload = $error === UPLOAD_ERR_OK ? fopen($field[1], 'rb') : false;
            if ($upload) {
                fwrite($body, '--' . $boundary . "\r\nContent-Disposition: form-data; name=" . $quote($field[0]) . '; filename='
                    . $quote($parts['name'][$i][1]) . "\r\nContent-Type: " . ($parts['type'][$i][1] ?: 'application/octet-stream') . "\r\n\r\n");
                stream_copy_to_stream($upload, $body);
                fwrite($body, "\r\n");
            }
        }
    }
    fwrite($body, '--' . $boundary . "--\r\n");
} else {
    stream_copy_to_stream(fopen('php://input', 'rb'), $body);
}
$size = ftell($body);
rewind($body);
if ($type !== '') {
    $headers[] = 'Content-Type: ' . $type;
}

if (function_exists('ini_set')) {
    ini_set('zlib.output_compression', '0');
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
header_remove();
$status = 0;
$curl = curl_init('http://127.0.0.1:%PORT%' . $uri);
$options = [CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_PROXY => '', CURLOPT_PATH_AS_IS => true,
    CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
    CURLOPT_HEADERFUNCTION => function ($curl, $line) use (&$status) {
        $text = trim($line);
        if (preg_match('#^HTTP/\S+ (\d{3})#', $text, $match)) {
            $status = (int)$match[1];
            if ($status >= 200) {
                http_response_code($status);
            }
        } elseif ($status >= 200 && strpos($text, ':') !== false
            && !preg_match('/^(connection|keep-alive|transfer-encoding|date|server)\s*:/i', $text)) {
            header($text, false, $status);
        }
        return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => function ($curl, $data) {
        echo $data;
        flush();
        return connection_aborted() ? 0 : strlen($data);
    }];
$options[CURLOPT_CUSTOMREQUEST] = $method;
if ($method === 'HEAD') {
    $options[CURLOPT_NOBODY] = true;
} elseif ($size > 0 || in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    $options += [CURLOPT_UPLOAD => true, CURLOPT_INFILESIZE => $size, CURLOPT_READFUNCTION => function ($curl, $file, $length) use ($body) {
        return (string)fread($body, $length);
    }];
}
curl_setopt_array($curl, $options);
if (curl_exec($curl) === false && $status === 0) {
    rollout_stop(503, 'Aplikasi sedang dinyalakan. Muat ulang halaman ini sebentar lagi.<br>The application is starting. Reload this page in a moment.');
}

PHP;
    return strtr($template, ['%VERSION%' => preg_replace('/[^0-9A-Za-z._+-]/', '', $version), '%PORT%' => (string)$port]);
}

/** Before the switch: storage/ of the site, and what the release brings into the website folder (a copy of its public/,
 * the program reads its own, and index.php). */
function ra_rust_prepare(array &$state, array $p): array
{
    $version = ra_version((string)($p['version'] ?? ''));
    $release = ra_data() . '/releases/' . $version;
    $shared = ra_dir('shared');
    if (!function_exists('curl_init') || ra_disabled('curl_exec')) {
        throw new RaError(422, 'no_curl', 'enable the PHP extension curl: the website passes its requests on to the program with it');
    }
    $program = ra_rust_program($version);
    if (!is_file($shared . '/.env')) {
        throw new RaError(422, 'no_env', 'the .env of the site is not set yet: fill it in the dashboard (site page, .env) and deploy again');
    }
    if (!is_dir($shared . '/storage') && is_dir($release . '/storage') && !is_link($release . '/storage')) {
        @rename($release . '/storage', $shared . '/storage');
    }
    ra_laravel_skeleton($shared . '/storage');
    $port = ra_rust_state($state)['port'];
    $web = __DIR__;                                                  // the live release has its files there already
    if ($version !== ($state['current'] ?? null)) {
        $web = $release . '/rollout-web';
        if (is_dir($release . '/public') && !ra_copy($release . '/public', $web)) {
            return ['done' => false];
        }
        if (!is_file($web . '/.htaccess')) {                          // Apache and LiteSpeed; nginx: the panel's URL rewrite
            ra_write_file($web . '/.htaccess', "DirectoryIndex index.php\n<IfModule mod_rewrite.c>\n    RewriteEngine On\n"
                . "    RewriteCond %{HTTP:Authorization} .\n    RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
                . "    RewriteCond %{REQUEST_FILENAME} !-d\n    RewriteCond %{REQUEST_FILENAME} !-f\n    RewriteRule ^ index.php [L]\n</IfModule>\n");
        }
    }
    ra_write_file($web . '/index.php', ra_rust_front($port, $version));
    return ['done' => true, 'program' => $program, 'port' => $port, 'app_url' => (string)(ra_env($shared . '/.env')['APP_URL'] ?? ''),
            'data_outside' => strpos(ra_data(), __DIR__ . '/') !== 0];
}

/** Ask the script to run a release ("" = none), or (task) its migrations; ra_rust_state() tells how it went. */
function ra_rust_run(array &$state, array $p): array
{
    $token = bin2hex(random_bytes(6));
    $version = (string)($p['version'] ?? '');
    $line = $version === '' ? $token : $token . ' ' . ra_version($version) . ' ' . ra_rust_program(ra_version($version));
    ra_rust_file(empty($p['task']) ? 'wanted' : 'task', $line . "\n");
    return ['token' => $token];
}

// ------------------------------------------------------------------ a hosting in another network: this file calls the dashboard

/** PHP can make HTTP requests: curl, or PHP's http stream (allow_url_fopen). */
function ra_calls_out(): bool
{
    return (function_exists('curl_init') && !ra_disabled('curl_exec')) || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN);
}

/**
 * An HTTP request from this hosting (curl when it is there, else PHP's http stream); certificates are checked.
 * -> [status (0: no answer), body, error, address of a redirect]
 */
function ra_http(string $method, string $url, array $headers, string $body, int $timeout, bool $follow = false): array
{
    if (function_exists('curl_init') && !ra_disabled('curl_exec')) {
        $curl = curl_init($url);
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min(10, $timeout), CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_HTTPHEADER => array_merge($headers, ['Expect:']), CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_MAXREDIRS => 5];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($curl, $options);
        $answer = curl_exec($curl);
        if ($answer === false) {
            return [0, '', curl_error($curl), ''];
        }
        return [(int)curl_getinfo($curl, CURLINFO_HTTP_CODE), (string)$answer, '', (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL)];
    }
    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return [0, '', 'PHP cannot make requests: enable the curl extension or allow_url_fopen', ''];
    }
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body,
        'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => $follow ? 1 : 0, 'max_redirects' => 6]]);
    $answer = @file_get_contents($url, false, $context);
    $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?: [])
        : (get_defined_vars()['http_response_header'] ?? []);
    $status = 0;
    $location = '';
    foreach ($lines as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $match)) {
            $status = (int)$match[1];
        } elseif (stripos((string)$line, 'Location:') === 0) {
            $location = trim(substr((string)$line, 9));
        }
    }
    if ($answer === false && $status === 0) {
        return [0, '', (string)(error_get_last()['message'] ?? 'no answer'), ''];
    }
    return [$status, (string)$answer, '', $location];
}

function ra_dashboard(string $path): string
{
    return rtrim(RA_DASHBOARD, '/') . $path;
}

/** What went wrong when this file called the dashboard, in words. */
function ra_poll_problem(int $status, string $answer, string $error, string $location): string
{
    if ($status === 0) {
        return 'cannot reach the dashboard ' . RA_DASHBOARD . ($error !== '' ? ': ' . $error : '');
    }
    if ($status >= 300 && $status < 400) {
        $access = stripos($location, 'cloudflareaccess.com') !== false || stripos($location, '/cdn-cgi/access') !== false;
        return 'the dashboard answered HTTP ' . $status . ($location !== '' ? ' (to ' . substr($location, 0, 120) . ')' : '')
            . ($access ? ': a sign-in in front of the dashboard (Cloudflare Access) must let /api/v1/agent/ through' : '');
    }
    $doc = json_decode($answer, true);
    if (is_array($doc) && isset($doc['error']['message'])) {
        return 'the dashboard answered HTTP ' . $status . ': ' . substr((string)$doc['error']['message'], 0, 300);
    }
    return 'the dashboard answered HTTP ' . $status . ' (is ' . RA_DASHBOARD . ' the address of Arsika Rollout Manager?)';
}

/**
 * For the page: can this hosting call the dashboard? Needed when the dashboard's server cannot open this address.
 * -> [ok|warn, note, the dashboard's time (null: not known)]
 */
function ra_dashboard_check(): array
{
    if (!ra_calls_out()) {
        return ['warn', 'PHP tidak bisa membuat request keluar (aktifkan curl) / PHP cannot make requests (enable curl)', null];
    }
    list($status, $answer, $error, $location) = ra_http('GET', ra_dashboard('/api/v1/agent/ping'),
        ['User-Agent: arsika-rollout-agent/' . RA_VERSION, 'Accept: application/json'], '', 6);
    $doc = json_decode($answer, true);
    if ($status === 200 && is_array($doc) && isset($doc['data']['app'])) {
        return ['ok', 'dasbor menjawab / the dashboard answers', is_int($doc['data']['time'] ?? null) ? $doc['data']['time'] : null];
    }
    return ['warn', ra_poll_problem($status, $answer, $error, $location), null];
}

/** Remember how the calls go (under the lock of the requests). -> the state */
function ra_poll_note(array $values): array
{
    $lock = @fopen(ra_data() . '/lock', 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
    try {
        $state = ra_load();
        $state['pull'] = $values + ($state['pull'] ?? []);
        ra_save($state);
        return $state;
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** Why this file does not call the dashboard ('' = it calls). */
function ra_poll_stop(array $state): string
{
    if (ra_is_template()) {
        return 'template';
    }
    if ((string)($state['secret'] ?? '') === '') {
        if (!ra_pairing_open($state)) {
            return 'not connected';
        }
        return time() < (int)($state['pull']['until'] ?? 0) ? '' : 'waiting for its page';
    }
    return ($state['pull']['mode'] ?? '') === 'pull' ? '' : 'connected directly';
}

function ra_poll_key(array $state): string
{
    $secret = (string)($state['secret'] ?? '');
    return $secret !== '' ? $secret : (ra_pairing_open($state) ? RA_PAIRING_KEY : '');
}

/** The signed headers of one call (with the dashboard's time). */
function ra_poll_headers(string $key, string $url, ?array $answer, int $wait, string $nonce): array
{
    $ts = (string)(time() + ra_clock());
    $fields = [RA_VERSION, $url, (string)($answer['nonce'] ?? ''), (string)(int)($answer['status'] ?? 0), (string)($answer['type'] ?? '')];
    $message = implode("\n", array_merge(['POLL', RA_SITE, $ts, $nonce], $fields, [hash('sha256', (string)($answer['body'] ?? ''))]));
    return ['Content-Type: application/octet-stream', 'User-Agent: arsika-rollout-agent/' . RA_VERSION, 'X-Rollout-Timestamp: ' . $ts,
            'X-Rollout-Nonce: ' . $nonce, 'X-Rollout-Signature: ' . hash_hmac('sha256', $message, $key), 'X-Rollout-Agent: ' . $fields[0],
            'X-Rollout-Agent-Url: ' . $fields[1], 'X-Rollout-Result: ' . $fields[2], 'X-Rollout-Result-Status: ' . $fields[3],
            'X-Rollout-Result-Type: ' . $fields[4], 'X-Rollout-Wait: ' . $wait];
}

/**
 * One call: the answer to the last request (if any), then the next request (the dashboard holds the call up to $wait
 * seconds while there is nothing to do). -> [HTTP status, data (or the error document), problem ('' when it worked)]
 */
function ra_poll_call(string $key, string $url, ?array $answer, int $wait): array
{
    for ($try = 1; ; $try++) {
        $nonce = bin2hex(random_bytes(16));
        list($status, $body, $error, $location) = ra_http('POST', ra_dashboard('/api/v1/agent/' . rawurlencode(RA_SITE) . '/poll'),
            ra_poll_headers($key, $url, $answer, $wait, $nonce), (string)($answer['body'] ?? ''), $wait + 25);
        $doc = json_decode($body, true);
        if ($status === 200 && is_array($doc) && isset($doc['data']) && is_array($doc['data'])) {
            return [$status, $doc['data'], ''];
        }
        if ($try === 1 && $status >= 400 && is_array($doc) && ra_clock_learn($doc, $key, $nonce)) {
            continue;                                                // the clocks differ: once more, with the dashboard's time
        }
        return [$status, is_array($doc) ? $doc : [], ra_poll_problem($status, $body, $error, $location)];
    }
}

/** Run a request of the runner taken from the dashboard (signed by the runner, checked like a request to this file). */
function ra_poll_run(array $command): array
{
    $uri = (string)($command['uri'] ?? '');
    $query = [];
    parse_str((string)parse_url($uri, PHP_URL_QUERY), $query);
    $body = base64_decode((string)($command['body'] ?? ''), true);
    $nonce = (string)($command['nonce'] ?? '');
    $GLOBALS['ra_start'] = microtime(true);                          // ra_left(): the time budget counts per request
    if (!ra_disabled('set_time_limit')) {
        @set_time_limit(120);
    }
    $GLOBALS['ra_pulled'] = $nonce;
    if ($body === false) {
        $answer = [400, 'application/json; charset=utf-8', ra_json(['ok' => false, 'error' => ['code' => 'bad_request', 'message' => 'invalid request']])];
    } else {
        $answer = ra_handle(['uri' => $uri, 'ts' => (int)($command['ts'] ?? 0), 'nonce' => $nonce,
                             'signature' => (string)($command['signature'] ?? '')], $body, $query);
    }
    $GLOBALS['ra_pulled'] = '';
    return ['nonce' => $nonce, 'status' => $answer[0], 'type' => $answer[1], 'body' => $answer[2], 'action' => (string)($query['action'] ?? '')];
}

/** The answer to a request taken from the dashboard when this PHP request ends early (exit in an artisan command). */
function ra_poll_answer(array $answer): void
{
    $key = (string)($GLOBALS['ra_poll']['key'] ?? '');
    if ($key !== '') {
        ra_poll_call($key, (string)($GLOBALS['ra_poll']['url'] ?? ra_url()), $answer, 0);
    }
}

/**
 * This file calls the dashboard because the runner cannot open its address (another network, no public address): it
 * takes the runner's next request, runs it and sends the answer with its next call. One round lasts up to RA_POLL_SPAN
 * seconds; the next round runs in a new request to this file (PHP's time limit). After the server restarted, an open
 * page of this file or a cron task (GET <this file>?poll=run) starts it again. -> the state of the calls
 */
function ra_poll(bool $page = false): array
{
    $state = ra_load();
    if ($page && (string)($state['secret'] ?? '') === '' && ra_pairing_open($state)) {
        $state = ra_poll_note(['until' => time() + 900]);           // the page is open: call while it waits for the dashboard
    }
    $guard = @fopen(ra_data() . '/poll.lock', 'c');
    if ($guard === false || !flock($guard, LOCK_EX | LOCK_NB)) {
        if ($guard !== false) {
            fclose($guard);
        }
        return ra_poll_status($state);                               // a round is running already
    }
    if (ra_poll_stop($state) !== '') {
        flock($guard, LOCK_UN);
        fclose($guard);
        return ra_poll_status($state);
    }
    if (function_exists('ignore_user_abort')) {
        @ignore_user_abort(true);                                    // the page or a cron task may stop waiting
    }
    $max = (int)($GLOBALS['ra_limit'] ?? ini_get('max_execution_time'));    // the hosting's limit, not the one set above
    $span = $max > 0 ? max(5, min(RA_POLL_SPAN, $max - 10)) : RA_POLL_SPAN;
    if (!ra_disabled('set_time_limit')) {
        @set_time_limit($span + 150);
    }
    $url = substr(ra_url(), 0, 500);
    $GLOBALS['ra_poll'] = ['lock' => $guard, 'url' => $url, 'open' => true, 'key' => ''];
    register_shutdown_function('ra_poll_shutdown');
    $deadline = microtime(true) + $span;
    $answer = null;                                                  // sent with the next call
    $last = false;                                                   // the round ends once the answer is sent
    $quick = false;                                                  // send the answer at once (while connecting)
    $refused = false;
    while (true) {
        $state = ra_load();
        $key = $answer !== null ? (string)$GLOBALS['ra_poll']['key'] : ra_poll_key($state);
        $left = $deadline - microtime(true);
        $wait = $last || $quick || ra_poll_stop($state) !== '' || $left < 2 ? 0 : (int)max(1, min(RA_POLL_WAIT, $left - 1));
        if (($answer === null && $wait === 0) || $key === '') {
            break;
        }
        list($status, $data, $problem) = ra_poll_call($key, $url, $answer, $wait);
        if ($problem === '') {
            $answer = null;
            $quick = false;
            ra_poll_note(['at' => time(), 'error' => '']);
            if (!empty($data['stop'])) {
                ra_poll_note(['mode' => 'direct']);                  // connected directly: the runner calls this file
                break;
            }
            if ($last) {
                break;
            }
            if (isset($data['command']) && is_array($data['command'])) {
                $GLOBALS['ra_poll']['key'] = $key;                   // the answer is signed with the key that took it
                $answer = ra_poll_run($data['command']);
                // a new agent file, an application loaded by artisan, a forgotten secret: go on in a new PHP request
                $last = in_array($answer['action'], ['self-update', 'artisan', 'forget'], true);
                $quick = $answer['action'] === 'pair';
            }
            continue;
        }
        ra_poll_note(['error' => $problem]);
        if (in_array($status, [401, 403, 404, 429], true) && isset($data['error'])) {
            $refused = true;                                         // the dashboard refuses this file (removed, new file, locked)
            break;
        }
        // the dashboard or the network is down: try again a little later (an answer not sent by the end of the round is
        // lost, its request times out); a round lasts its full time, so a dashboard that is down is not called in a loop
        $pause = min(10.0, $deadline - microtime(true));
        if ($pause > 0) {
            usleep((int)($pause * 1000000));
        }
        if (microtime(true) >= $deadline) {
            break;
        }
    }
    $GLOBALS['ra_poll']['open'] = false;
    ra_poll_end($guard, $url, !$refused);
    return ra_poll_status(ra_load());
}

/** Release the round; the next one runs in a new request to this file while it should keep calling. */
function ra_poll_end($guard, string $url, bool $again): void
{
    if (is_resource($guard)) {
        flock($guard, LOCK_UN);
        fclose($guard);
    }
    if ($again && ra_poll_stop(ra_load()) === '') {
        ra_kick($url . '?poll=run');
    }
}

/** A round that ended early (an exit in an artisan command, a fatal error): the next one runs in a new request. */
function ra_poll_shutdown(): void
{
    $poll = $GLOBALS['ra_poll'] ?? null;
    if (!is_array($poll) || empty($poll['open'])) {
        return;
    }
    $GLOBALS['ra_poll']['open'] = false;
    if (!empty($GLOBALS['ra_pulled'])) {
        ra_artisan_guard();                // PHP ended inside a request taken from the dashboard: its answer before the next round
    }
    ra_poll_end($poll['lock'], (string)$poll['url'], true);
}

/** Start a request to this file without waiting for its answer. */
function ra_kick(string $url): void
{
    if (function_exists('curl_init') && !ra_disabled('curl_exec')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOSIGNAL => true, CURLOPT_CONNECTTIMEOUT_MS => 1000,
                                  CURLOPT_TIMEOUT_MS => 1500, CURLOPT_HTTPHEADER => ['User-Agent: arsika-rollout-agent/' . RA_VERSION],
                                  CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
        @curl_exec($curl);
        return;
    }
    $parts = parse_url($url);
    $secure = ($parts['scheme'] ?? 'http') === 'https';
    $host = (string)($parts['host'] ?? '');
    if ($host === '' || ra_disabled('fsockopen')) {
        return;
    }
    $port = (int)($parts['port'] ?? ($secure ? 443 : 80));
    $socket = @fsockopen(($secure ? 'ssl://' : '') . $host, $port, $errno, $error, 2);
    if ($socket === false) {
        return;
    }
    fwrite($socket, 'GET ' . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '') . " HTTP/1.1\r\nHost: " . $host
        . (isset($parts['port']) ? ':' . $port : '') . "\r\nUser-Agent: arsika-rollout-agent/" . RA_VERSION . "\r\nConnection: close\r\n\r\n");
    usleep(300000);
    fclose($socket);
}

/** For the page: paired, how, the last call to the dashboard and its problem, a round running. */
function ra_poll_status(array $state): array
{
    $pull = $state['pull'] ?? [];
    $running = false;
    $guard = @fopen(ra_data() . '/poll.lock', 'c');
    if ($guard !== false) {
        $running = !flock($guard, LOCK_EX | LOCK_NB);
        if (!$running) {
            flock($guard, LOCK_UN);
        }
        fclose($guard);
    }
    return ['paired' => (string)($state['secret'] ?? '') !== '', 'mode' => (string)($pull['mode'] ?? ''), 'running' => $running,
            'contact' => isset($pull['at']) ? max(0, time() - (int)$pull['at']) : null, 'error' => (string)($pull['error'] ?? '')];
}

/** GET an address from the hosting: the health check of a site that only the network of the hosting can open. */
function ra_fetch(array &$state, array $p): array
{
    $url = (string)($p['url'] ?? '');
    if (!preg_match('#^https?://[^\s/?\#]+#i', $url)) {
        throw new RaError(422, 'bad_url', 'not an http(s) address: ' . substr($url, 0, 200));
    }
    list($status, $body, $error) = ra_http('GET', $url, ['User-Agent: arsika-rollout-manager/' . RA_VERSION, 'Cache-Control: no-cache'], '',
        max(2, min(30, (int)($p['timeout'] ?? 10))), true);
    if ($status === 0) {
        throw new RaError(502, 'fetch_failed', 'the hosting cannot open ' . substr($url, 0, 200) . ': ' . $error);
    }
    return ['status' => $status, 'body' => substr($body, 0, 1 << 20)];
}

// ------------------------------------------------------------------ one request of the runner

/**
 * One signed request of the runner: sent to this file over HTTP, or taken from the dashboard by ra_poll() when the
 * runner cannot open this address. $request: uri (path and query as signed), ts, nonce, signature.
 * -> [HTTP status, content type, bytes]
 */
function ra_handle(array $request, string $body, array $query): array
{
    $json = 'application/json; charset=utf-8';
    $lock = null;
    try {
        if (ra_is_template()) {
            throw new RaError(503, 'template', 'this is the template of the agent: download the agent file from the dashboard');
        }
        $action = (string)($query['action'] ?? '');
        $lock = fopen(ra_data() . '/lock', 'c');
        if ($lock !== false) {
            flock($lock, LOCK_EX);
        }
        $state = ra_load();
        $used = ra_auth($state, $action, $body, $request);
        ra_save($state);
        if ($used === 'pairing' && !in_array($action, ['hello', 'pair'], true)) {
            throw new RaError(401, 'not_paired', 'connect the site first');
        }
        ra_journal($state);                                          // finish a switch that an earlier request left open
        $params = $action === 'upload' ? $query : (json_decode($body === '' ? '{}' : $body, true) ?: []);
        $handlers = [
            'hello' => function (&$state, $p) { return ra_info($state); },
            'pair' => 'ra_pair', 'forget' => 'ra_forget', 'status' => 'ra_status',
            'upload' => 'ra_upload', 'finish-upload' => 'ra_finish_upload', 'extract' => 'ra_extract',
            'activate' => 'ra_activate', 'delete-release' => 'ra_delete_release', 'migrate' => 'ra_migrate',
            'backup' => 'ra_backup', 'download' => 'ra_download', 'clear' => 'ra_clear',
            'restore-files' => 'ra_restore_files', 'restore-db' => 'ra_restore_db',
            'self-update' => 'ra_self_update', 'env-read' => 'ra_env_read', 'env-write' => 'ra_env_write',
            'laravel-prepare' => 'ra_laravel_prepare', 'laravel-finish' => 'ra_laravel_finish',
            'laravel-migrations' => 'ra_laravel_migrations', 'artisan' => 'ra_artisan', 'fetch' => 'ra_fetch',
            'rust-state' => 'ra_rust_state', 'rust-prepare' => 'ra_rust_prepare', 'rust-run' => 'ra_rust_run',
        ];
        if (!isset($handlers[$action])) {
            throw new RaError(404, 'unknown_action', 'unknown action: ' . $action);
        }
        $result = call_user_func_array($handlers[$action], [&$state, $params, $body]);
        ra_save($state);
        if ($result instanceof RaRaw) {
            return [200, 'application/octet-stream', $result->bytes];
        }
        return [200, $json, ra_json(['ok' => true, 'data' => $result])];
    } catch (RaError $error) {
        $GLOBALS['ra_artisan_done'] = true;                          // answered here: the artisan guard stays quiet
        $detail = ['code' => $error->name, 'message' => $error->getMessage()] + ($error->fields ? ['fields' => $error->fields] : []);
        return [$error->status, $json, ra_json(['ok' => false, 'error' => $detail])];
    } catch (Throwable $error) {
        $GLOBALS['ra_artisan_done'] = true;
        return [500, $json, ra_json(['ok' => false, 'error' => ['code' => 'agent_error', 'message' => $error->getMessage()]])];
    } finally {
        if (is_resource($lock)) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

// ------------------------------------------------------------------ the page in the browser

/** For the page: how to let PHP write into the website folder (on one's own server, one command as root). */
function ra_writable_hint(callable $e): string
{
    $user = $group = '';
    if (!ra_disabled('posix_geteuid') && !ra_disabled('posix_getpwuid') && !ra_disabled('posix_getegid') && !ra_disabled('posix_getgrgid')) {
        $user = (string)(@posix_getpwuid(posix_geteuid())['name'] ?? '');
        $group = (string)(@posix_getgrgid(posix_getegid())['name'] ?? '');
    }
    $who = $user !== '' ? ' (user ' . $e($user) . ')' : '';
    $text = '<p>PHP' . $who . ' belum bisa menulis di folder ini. Di server sendiri (VM/VPS), jalankan perintah ini sebagai root lalu muat ulang '
        . 'halaman ini; di hosting, atur izin folder lewat file manager-nya.<br><small>PHP' . $who . ' cannot write to this folder. On your own '
        . 'server (VM/VPS) run this as root and reload this page; on a hosting, set the permissions of the folder in its file manager.</small></p>';
    if ($user !== '' && $user !== 'root') {
        $text .= '<p><code>chown -R ' . $e($user . ($group !== '' ? ':' . $group : '')) . ' ' . $e(__DIR__) . '</code></p>';
    }
    return $text;
}

function ra_page(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow');
    $e = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
    $json = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
    // while the page is open it lets this file call the dashboard (?poll=run), so a dashboard that cannot open this
    // address (another network) can still connect it; ?poll=status shows how it goes
    $poller = function (bool $connecting) use ($json) {
        $text = ['wait' => 'Menunggu konfirmasi di dasbor… / Waiting for the confirmation in the dashboard…',
                 'ok' => 'Terhubung. / Connected.', 'calling' => 'Menghubungi dasbor… / Calling the dashboard…',
                 'seen' => 'Terakhir menghubungi dasbor: %s detik lalu / Last call to the dashboard: %s seconds ago'];
        return '<script>(function(){var s=document.getElementById("ra-state"),t=' . json_encode($text, $json) . ',c=' . ($connecting ? 'true' : 'false')
            . ',done=false;function show(d){if(!d||done)return;if(c&&d.paired){done=true;s.className="ok";s.textContent=t.ok;'
            . 'setTimeout(function(){location.reload();},1500);return;}s.className=d.error?"warn":"";s.textContent=d.error?d.error'
            . ':(d.contact===null?t.calling:(c?t.wait:t.seen.replace(/%s/g,d.contact)));}function get(q){return fetch("?poll="+q,'
            . '{cache:"no-store"}).then(function(r){return r.json();}).then(show,function(){});}function run(){if(done)return;'
            . 'get(c?"run&page=1":"run").then(function(){if(c&&!done)setTimeout(run,2000);});}run();setInterval(function(){'
            . 'if(!done)get("status");},3000);})();</script>';
    };
    $body = '';
    if (ra_is_template()) {
        $body = '<p class="bad">Ini file contoh. Unduh file agen dari dasbor (Situs → Hosting → Unduh file agen).<br><small>This is the template: download the agent file from the dashboard.</small></p>';
    } else {
        $problem = '';
        try {
            $state = ra_load();
            $info = ra_info($state);
        } catch (Throwable $error) {
            $state = [];
            $info = null;
            $problem = $error->getMessage();                         // e.g. PHP cannot write into the website folder
        }
        if ($info !== null && $info['paired'] && $info['mode'] === 'pull') {
            $cron = ra_url() . '?poll=run';
            $body = '<p class="ok">Terhubung. Situs ini di-update oleh Arsika Rollout Manager.<br><small>Connected: this website is updated by Arsika Rollout Manager.</small></p>'
                . '<p>Server cicd tidak bisa membuka alamat ini (jaringan lain), jadi file ini yang menghubungi dasbor dan menjaga sambungannya. '
                . 'Setelah server ini restart, buka halaman ini sekali lagi, atau pasang tugas cron yang membuka alamat ini tiap 5 menit:<br>'
                . '<small>The cicd server cannot open this address (another network), so this file calls the dashboard and keeps calling. '
                . 'After this server restarts, open this page once more, or add a cron task that opens this address every 5 minutes:</small></p>'
                . '<p><code>' . $e($cron) . '</code></p><p id="ra-state"></p>' . $poller(false);
        } elseif ($info !== null && $info['paired']) {
            $body = '<p class="ok">Terhubung. Situs ini di-update oleh Arsika Rollout Manager.<br><small>Connected: this website is updated by Arsika Rollout Manager.</small></p>';
        } else {
            if ($info !== null && ra_pairing_open($state)) {
                try {
                    ra_poll_note(['until' => time() + 900]);         // the page is open: this file may call the dashboard
                } catch (Throwable $error) {
                    $problem = $error->getMessage();
                }
            }
            $https = strncmp(ra_url(), 'https://', 8) === 0;
            $dash = ra_dashboard_check();
            $writable = $info !== null && $info['writable'] && $problem === '';
            $checks = [                                                // [what, ok | warn | bad, note]
                ['PHP ' . PHP_VERSION, version_compare(PHP_VERSION, '7.4', '>=') ? 'ok' : 'bad', 'PHP 7.4+'],
                ['ZipArchive', class_exists('ZipArchive') ? 'ok' : 'bad', 'ekstensi zip / zip extension'],
                ['zlib', function_exists('gzopen') ? 'ok' : 'bad', 'backup database'],
                ['PDO: ' . (class_exists('PDO') ? implode(', ', PDO::getAvailableDrivers()) : '–'), class_exists('PDO') ? 'ok' : 'bad', 'database'],
                ['Folder bisa ditulis / writable', $writable ? 'ok' : 'bad', $problem],
                ['HTTPS', $https ? 'ok' : 'warn', $https ? '' : 'http juga boleh (mis. IP lokal), tetapi data dikirim tanpa enkripsi / '
                    . 'plain http works too (e.g. a local IP), but data travels unencrypted'],
                ['Menghubungi dasbor / Calls the dashboard', $dash[0], $dash[1] . ($dash[0] === 'ok' ? '' : ' (perlu kalau server cicd tidak bisa '
                    . 'membuka alamat ini, mis. jaringan lain / needed when the cicd server cannot open this address, e.g. another network)')],
            ];
            if ($dash[2] !== null && abs(time() - $dash[2]) >= 60) {                // the application here runs on this clock
                list($id, $en) = ra_span(time() - $dash[2]);
                $ahead = time() > $dash[2];
                $checks[] = ['Jam / Clock', 'warn', 'jam server ini ' . ($ahead ? 'lebih cepat ' : 'lebih lambat ') . $id . ' dari dasbor; '
                    . 'cicd menyesuaikan sendiri, tetapi aplikasi di sini memakai jam ini: setel jamnya (NTP, mis. timedatectl set-ntp true) / '
                    . "this server's clock is " . $en . ($ahead ? ' ahead of' : ' behind') . " the dashboard's; cicd adapts to it, but the "
                    . 'application here runs on this clock: set it (NTP, e.g. timedatectl set-ntp true)'];
            }
            $ready = $checks[0][1] === 'ok' && $checks[1][1] === 'ok' && $checks[4][1] === 'ok';
            $rows = '';
            foreach ($checks as $check) {
                $rows .= '<tr><td>' . $e($check[0]) . '</td><td class="' . $check[1] . '">' . ['ok' => '✓', 'warn' => '!', 'bad' => '✗'][$check[1]]
                    . '</td><td><small>' . $e($check[2]) . '</small></td></tr>';
            }
            // a query (not a #fragment) survives a sign-in in front of the dashboard, e.g. Cloudflare Access; only the
            // dashboard that knows this file's key can connect it, so the address may be changed safely. The dashboard
            // opens in a new tab: this page stays open and lets this file call the dashboard meanwhile
            $link = rtrim(RA_DASHBOARD, '/') . '/?connect=' . rawurlencode(RA_SITE) . '&agent=' . rawurlencode(ra_url());
            $form = '<form id="ra-connect"><label for="ra-dash">Alamat cicd (dasbor) / Address of the dashboard</label>'
                . '<input id="ra-dash" type="text" inputmode="url" required value="' . $e(RA_DASHBOARD) . '" placeholder="https://cicd.example.com">'
                . '<p><button class="button" type="submit">Hubungkan ke dasbor / Connect to the dashboard</button></p>'
                . '<p><small>Dasbor terbuka di tab baru; biarkan halaman ini terbuka sampai terhubung. Alamat dasbor sudah terisi; ubah hanya kalau dasbor dibuka lewat alamat lain.<br>'
                . 'The dashboard opens in a new tab; keep this page open until it is connected. The address is filled in; change it only when you open the dashboard at another address.</small></p></form>'
                . '<p id="ra-state"></p>'
                . '<script>document.getElementById("ra-connect").addEventListener("submit",function(e){e.preventDefault();'
                . 'var d=document.getElementById("ra-dash").value.trim().replace(/\/+$/,"");if(!/^https?:\/\//i.test(d)){d="https://"+d;}'
                . 'window.open(d+"/?connect="+encodeURIComponent(' . json_encode(RA_SITE, $json) . ')+"&agent="+encodeURIComponent('
                . json_encode(ra_url(), $json) . '),"_blank");});</script>'
                . '<noscript><p><a class="button" target="_blank" rel="noopener" href="' . $e($link) . '">Hubungkan ke dasbor / Connect to the dashboard</a></p></noscript>'
                . $poller(true);
            $body = '<p>File agen untuk situs <b>' . $e(RA_SITE) . '</b>. Periksa alamat dasbor, klik Hubungkan, lalu konfirmasi di dasbor.<br><small>Agent file of the site '
                . $e(RA_SITE) . ': check the address of the dashboard, click Connect, then confirm in the dashboard.</small></p><table>' . $rows . '</table>'
                . ($ready ? $form : '<p class="bad">Tempat ini belum memenuhi syarat di atas. / This place does not meet the requirements above.</p>'
                    . ($writable ? '' : ra_writable_hint($e)));
        }
    }
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Arsika Rollout Manager</title><style>body{font-family:system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 16px;color:#1f2937}'
        . 'h1{font-size:1.3rem}table{border-collapse:collapse;width:100%;margin-bottom:18px}td{border-bottom:1px solid #e5e7eb;padding:8px 6px}'
        . '.ok{color:#047857}.warn{color:#b45309}.bad{color:#b91c1c}label{display:block;font-weight:600;margin-bottom:6px}'
        . 'input{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px;font:inherit}'
        . 'code{word-break:break-all}'
        . '.button{display:inline-block;background:#4f46e5;color:#fff;padding:10px 18px;border:0;border-radius:999px;text-decoration:none;font:inherit;font-weight:600;cursor:pointer}</style></head>'
        . '<body><h1>Arsika Rollout Manager · agent ' . RA_VERSION . '</h1>' . $body . '</body></html>';
}

// ------------------------------------------------------------------ dispatch

if (PHP_SAPI === 'cli') {
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (isset($_GET['poll']) && !ra_is_template()) {
        // a round of calls to the dashboard (from the open page, a cron task or the round before), or how it goes
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        try {
            echo ra_json($_GET['poll'] === 'status' ? ra_poll_status(ra_load()) : ra_poll(!empty($_GET['page'])));
        } catch (Throwable $error) {
            echo ra_json(['error' => $error->getMessage()]);
        }
        return;
    }
    ra_page();
    return;
}
list($ra_status, $ra_type, $ra_bytes) = ra_handle([
    'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''), 'ts' => (int)($_SERVER['HTTP_X_ROLLOUT_TIMESTAMP'] ?? 0),
    'nonce' => (string)($_SERVER['HTTP_X_ROLLOUT_NONCE'] ?? ''), 'signature' => (string)($_SERVER['HTTP_X_ROLLOUT_SIGNATURE'] ?? ''),
], (string)file_get_contents('php://input'), $_GET);
// a web server may put its own page in place of these answers (aaPanel's nginx: 404, 502); the runner reads the code in the body
http_response_code(in_array($ra_status, [403, 404, 500, 502, 503], true) ? 422 : $ra_status);
header('Content-Type: ' . $ra_type);
header('Cache-Control: no-store');
if ($ra_type === 'application/octet-stream') {
    header('Content-Length: ' . strlen($ra_bytes));
}
echo $ra_bytes;
