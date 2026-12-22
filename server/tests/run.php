<?php
declare(strict_types=1);

/**
 * Zimamoto backend API tests.
 * Run: php server/tests/run.php
 * Starts the API and a mock Gemini server on free local ports, using a temp SQLite DB.
 * To run the same suite against MySQL/MariaDB:
 *   TEST_DB_DRIVER=mysql TEST_DB_HOST=127.0.0.1 TEST_DB_USER=root TEST_DB_PASSWORD= php server/tests/run.php
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__, 2);
$serverDir = dirname(__DIR__);
$php = PHP_BINARY;
$tmp = sys_get_temp_dir() . '/zimamoto-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/uploads', 0775, true);
$GLOBALS['tmpDir'] = $tmp;

function freePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException("Cannot open socket: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

$apiPort = freePort();
$mockPort = freePort();
$base = "http://127.0.0.1:{$apiPort}";
$mockBase = "http://127.0.0.1:{$mockPort}/v1beta";

$testDriver = strtolower((string) (getenv('TEST_DB_DRIVER') ?: 'sqlite'));
$mysqlHost = (string) (getenv('TEST_DB_HOST') ?: '127.0.0.1');
$mysqlPort = (int) (getenv('TEST_DB_PORT') ?: '3306');
$mysqlUser = (string) (getenv('TEST_DB_USER') ?: 'root');
$mysqlPass = (string) (getenv('TEST_DB_PASSWORD') ?: '');
$testDb = $testDriver === 'mysql' ? 'zimamoto_test_' . bin2hex(random_bytes(3)) : null;
$dbEnv = $testDriver === 'mysql'
    ? ['DB_DRIVER' => 'mysql', 'DB_HOST' => $mysqlHost, 'DB_PORT' => (string) $mysqlPort, 'DB_NAME' => (string) $testDb, 'DB_USER' => $mysqlUser, 'DB_PASSWORD' => $mysqlPass]
    : ['DB_DRIVER' => 'sqlite', 'DB_PATH' => $tmp . '/test.sqlite'];

$env = [
    'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
    ...$dbEnv,
    'STORAGE_PATH' => $tmp . '/uploads',
    'GEMINI_API_KEY' => 'test-key',
    'GEMINI_MODEL' => 'mock-model',
    'GEMINI_BASE_URL' => $mockBase,
    'ALLOWED_ORIGINS' => '*',
    'TOKEN_TTL_DAYS' => '30',
    // Keep the main suite below the limits; the rate-limit test starts its own server.
    'RATE_LIMIT_LOGIN' => '1000',
    'RATE_LIMIT_REGISTER' => '1000',
    'RATE_LIMIT_AI' => '1000',
];

$start = static function (array $cmd, string $log, ?array $extraEnv = null) use ($env, $serverDir): array {
    $out = fopen($log, 'a');
    $procEnv = $extraEnv !== null ? array_merge($env, $extraEnv) : $env;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => $out, 2 => $out], $pipes, $serverDir, $procEnv);
    if (!is_resource($proc)) {
        throw new RuntimeException('Could not start: ' . implode(' ', $cmd));
    }
    return [$proc, $pipes, $out];
};

$mock = $start([$php, '-S', "127.0.0.1:{$mockPort}", $serverDir . '/tests/mock_gemini.php'], $tmp . '/mock.log');
$api = $start([$php, '-S', "127.0.0.1:{$apiPort}", '-t', $serverDir . '/public', $serverDir . '/public/index.php'], $tmp . '/api.log');

$waitFor = static function (string $url): void {
    for ($i = 0; $i < 80; $i++) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 1]);
        $res = curl_exec($ch);
        
        if ($res !== false) {
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException("Server did not start: {$url}");
};
$waitFor($base . '/api/health');

$passed = 0;
$failed = 0;
$failures = [];

function check(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException($message);
    }
}

function same(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')');
    }
}

function test(string $name, callable $fn): void
{
    global $passed, $failed, $failures;
    try {
        $fn();
        $passed++;
        echo "  PASS  {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        $failures[] = "{$name}: {$e->getMessage()}";
        echo "  FAIL  {$name}\n        {$e->getMessage()}\n";
    }
}

function testPdo(): PDO
{
    global $dbEnv;
    if (($dbEnv['DB_DRIVER'] ?? 'sqlite') === 'mysql') {
        return new PDO(
            'mysql:host=' . $dbEnv['DB_HOST'] . ';port=' . $dbEnv['DB_PORT'] . ';dbname=' . $dbEnv['DB_NAME'] . ';charset=utf8mb4',
            (string) $dbEnv['DB_USER'],
            (string) $dbEnv['DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }
    return new PDO('sqlite:' . $dbEnv['DB_PATH']);
}

/**
 * @param array<string, mixed>|null $body
 * @param array<string, mixed> $opts
 * @return array{status: int, json: array<string, mixed>, raw: string, headers: array<string, string>}
 */
function req(string $method, string $path, ?array $body = null, ?string $token = null, array $opts = []): array
{
    global $base;
    $ch = curl_init($base . $path);
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $responseHeaders = [];
    $curlOpts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => false];
    $curlOpts[CURLOPT_HEADERFUNCTION] = static function ($ch, string $line) use (&$responseHeaders): int {
        $pos = strpos($line, ':');
        if ($pos !== false) {
            $responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
        return strlen($line);
    };
    if (isset($opts['multipart'])) {
        $curlOpts[CURLOPT_POSTFIELDS] = $opts['multipart'];
    } elseif ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $curlOpts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    $curlOpts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $curlOpts);
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
    $json = json_decode($raw, true);
    return ['status' => $status, 'json' => is_array($json) ? $json : [], 'raw' => $raw, 'headers' => $responseHeaders];
}

$state = [];

try {
    // ---------- Health, registration, login ----------
    test('health endpoint responds', function () {
        $r = req('GET', '/api/health');
        same(200, $r['status'], 'health status');
        same('ok', $r['json']['data']['status'] ?? null, 'health payload');
    });

    test('unknown endpoint returns JSON 404 and wrong method returns 405', function () {
        $r = req('GET', '/api/nope');
        same(404, $r['status'], '404 status');
        check(isset($r['json']['message']), '404 has message');
        $r = req('DELETE', '/api/health');
        same(405, $r['status'], '405 status');
    });

    test('registration validates input', function () {
        $r = req('POST', '/api/auth/register', ['name' => 'A', 'email' => 'not-an-email', 'password' => 'short']);
        same(422, $r['status'], 'validation status');
        check(isset($r['json']['errors']['email'], $r['json']['errors']['password'], $r['json']['errors']['name']), 'field errors present');
    });

    test('register, me, logout, login flow', function () use (&$state) {
        $r = req('POST', '/api/auth/register', [
            'name' => 'Amina Student', 'email' => 'amina@example.edu', 'password' => 'secret-pass-1',
            'university' => 'State University', 'programme' => 'Computer Science', 'yearOfStudy' => 2,
        ]);
        same(201, $r['status'], 'register status');
        check(isset($r['json']['data']['token']) && strlen($r['json']['data']['token']) > 30, 'token issued');
        check(!isset($r['json']['data']['user']['password']) && !isset($r['json']['data']['user']['password_hash']), 'no password leaked');
        $state['amina'] = ['token' => $r['json']['data']['token'], 'id' => $r['json']['data']['user']['id']];

        $r = req('POST', '/api/auth/register', ['name' => 'Dup', 'email' => 'AMINA@example.edu', 'password' => 'secret-pass-1']);
        same(422, $r['status'], 'duplicate email rejected');
        check(isset($r['json']['errors']['email']), 'duplicate email field error');

        $r = req('GET', '/api/auth/me', null, $state['amina']['token']);
        same(200, $r['status'], 'me status');
        same('amina@example.edu', $r['json']['data']['email'], 'me email');
        same(2, $r['json']['data']['yearOfStudy'], 'year cast to int');

        $r = req('GET', '/api/auth/me');
        same(401, $r['status'], 'me without token is 401');
        $r = req('GET', '/api/auth/me', null, 'not-a-real-token-aaaaaaaaaaaaaaaaaaaa');
        same(401, $r['status'], 'me with bad token is 401');

        $r = req('POST', '/api/auth/login', ['email' => 'amina@example.edu', 'password' => 'wrong-password']);
        same(401, $r['status'], 'wrong password rejected');
        $r = req('POST', '/api/auth/login', ['email' => 'amina@example.edu', 'password' => 'secret-pass-1']);
        same(200, $r['status'], 'login ok');
        $second = $r['json']['data']['token'];
        check($second !== $state['amina']['token'], 'new token per login');

        $r = req('POST', '/api/auth/logout', null, $second);
        same(200, $r['status'], 'logout ok');
        $r = req('GET', '/api/auth/me', null, $second);
        same(401, $r['status'], 'token revoked after logout');
        $r = req('GET', '/api/auth/me', null, $state['amina']['token']);
        same(200, $r['status'], 'other session still valid');
    });

    test('profile update and password change', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('PUT', '/api/profile', ['name' => 'Amina S.', 'email' => 'amina@example.edu', 'university' => 'Tech University', 'programme' => 'CS', 'yearOfStudy' => 3], $t);
        same(200, $r['status'], 'profile update');
        same('Amina S.', $r['json']['data']['name'], 'profile name');
        same(3, $r['json']['data']['yearOfStudy'], 'profile year');

        $r = req('POST', '/api/profile/password', ['currentPassword' => 'bad-pass', 'password' => 'new-secret-22', 'passwordConfirmation' => 'new-secret-22'], $t);
        same(422, $r['status'], 'wrong current password rejected');
        $r = req('POST', '/api/profile/password', ['currentPassword' => 'secret-pass-1', 'password' => 'new-secret-22', 'passwordConfirmation' => 'different-33'], $t);
        same(422, $r['status'], 'mismatched confirmation rejected');
        $r = req('POST', '/api/profile/password', ['currentPassword' => 'secret-pass-1', 'password' => 'new-secret-22', 'passwordConfirmation' => 'new-secret-22'], $t);
        same(200, $r['status'], 'password changed');
        $r = req('POST', '/api/auth/login', ['email' => 'amina@example.edu', 'password' => 'secret-pass-1']);
        same(401, $r['status'], 'old password rejected');
        $r = req('POST', '/api/auth/login', ['email' => 'amina@example.edu', 'password' => 'new-secret-22']);
        same(200, $r['status'], 'new password works');
        $state['amina']['token'] = $r['json']['data']['token'];
    });

    // ---------- Second user for isolation checks ----------
    $r = req('POST', '/api/auth/register', ['name' => 'Baraka Other', 'email' => 'baraka@example.edu', 'password' => 'other-pass-99']);
    $state['baraka'] = ['token' => $r['json']['data']['token'], 'id' => $r['json']['data']['user']['id']];

    // ---------- Subjects ----------
    test('subject CRUD, duplicate prevention, search, archive, delete', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('POST', '/api/subjects', ['name' => '  Human   Physiology ', 'code' => 'hpl 101', 'description' => 'Body systems', 'academicYear' => 'Year 2'], $t);
        same(201, $r['status'], 'create subject');
        $s = $r['json']['data'];
        same('Human Physiology', $s['name'], 'whitespace collapsed');
        same('HPL 101', $s['code'], 'code upper-cased');
        $state['subject'] = $s;

        $r = req('POST', '/api/subjects', ['name' => 'human physiology'], $t);
        same(422, $r['status'], 'duplicate name rejected (case-insensitive)');
        check(isset($r['json']['errors']['name']), 'duplicate name field error');

        $r = req('POST', '/api/subjects', ['name' => ''], $t);
        same(422, $r['status'], 'empty name rejected');

        $r = req('POST', '/api/subjects', ['name' => 'Organic Chemistry', 'code' => 'CHM 201'], $t);
        same(201, $r['status'], 'second subject created');
        $state['subject2'] = $r['json']['data'];

        $r = req('GET', '/api/subjects?search=chem', null, $t);
        same(200, $r['status'], 'search subjects');
        same(1, count($r['json']['data']), 'search finds one');
        same('Organic Chemistry', $r['json']['data'][0]['name'], 'search result');

        $r = req('PUT', '/api/subjects/' . $state['subject2']['id'], ['name' => 'Organic Chemistry II', 'code' => 'CHM 202', 'description' => null, 'academicYear' => 'Year 2'], $t);
        same(200, $r['status'], 'update subject');
        same('Organic Chemistry II', $r['json']['data']['name'], 'updated name');

        $r = req('PUT', '/api/subjects/' . $state['subject2']['id'], ['name' => 'HUMAN PHYSIOLOGY'], $t);
        same(422, $r['status'], 'rename to existing subject rejected');

        // Isolation
        $b = $state['baraka']['token'];
        $r = req('GET', '/api/subjects/' . $state['subject']['id'], null, $b);
        same(404, $r['status'], 'other user cannot view subject');
        $r = req('PUT', '/api/subjects/' . $state['subject']['id'], ['name' => 'Hacked'], $b);
        same(404, $r['status'], 'other user cannot edit subject');
        $r = req('DELETE', '/api/subjects/' . $state['subject']['id'], null, $b);
        same(404, $r['status'], 'other user cannot delete subject');

        // Archive frees the name, restore blocked while clash exists
        $r = req('POST', '/api/subjects/' . $state['subject2']['id'] . '/archive', null, $t);
        same(200, $r['status'], 'archive subject');
        same(true, $r['json']['data']['archived'], 'archived flag');
        $r = req('GET', '/api/subjects', null, $t);
        same(1, count($r['json']['data']), 'archived hidden from active list');
        $r = req('GET', '/api/subjects?archived=only', null, $t);
        same(1, count($r['json']['data']), 'archived listed separately');
        $r = req('GET', '/api/subjects?archived=all', null, $t);
        same(2, count($r['json']['data']), 'all listed');

        $r = req('POST', '/api/subjects', ['name' => 'organic chemistry ii'], $t);
        same(201, $r['status'], 'archived name can be reused');
        $reuse = $r['json']['data'];
        $r = req('POST', '/api/subjects/' . $state['subject2']['id'] . '/restore', null, $t);
        same(422, $r['status'], 'restore blocked when active duplicate exists');
        $r = req('DELETE', '/api/subjects/' . $reuse['id'], null, $t);
        same(200, $r['status'], 'delete unused subject');
        $r = req('POST', '/api/subjects/' . $state['subject2']['id'] . '/restore', null, $t);
        same(200, $r['status'], 'restore works after clash removed');
        same(false, $r['json']['data']['archived'], 'restored flag');

        $r = req('DELETE', '/api/subjects/' . $state['subject2']['id'], null, $t);
        same(200, $r['status'], 'delete second subject');
        $r = req('GET', '/api/subjects/' . $state['subject2']['id'], null, $t);
        same(404, $r['status'], 'deleted subject is gone');
    });

    // ---------- Documents ----------
    test('pasted text document validation, creation, listing, search', function () use (&$state, $tmp) {
        $t = $state['amina']['token'];
        $sid = $state['subject']['id'];
        $r = req('POST', '/api/documents', ['subjectId' => $sid, 'title' => 'Too short', 'content' => 'tiny'], $t);
        same(422, $r['status'], 'short text rejected');
        $r = req('POST', '/api/documents', ['subjectId' => 99999, 'title' => 'X', 'content' => str_repeat('Hello world. ', 5)], $t);
        same(404, $r['status'], 'unknown subject rejected');

        $text = "Photosynthesis is the process by which green plants use sunlight, water, and carbon dioxide to make glucose and oxygen. "
            . "It takes place in the chloroplasts and is divided into light-dependent reactions and the Calvin cycle. "
            . "Chlorophyll absorbs light energy. The Calvin cycle fixes carbon dioxide into glucose using ATP and NADPH.";
        $r = req('POST', '/api/documents', ['subjectId' => $sid, 'title' => 'Photosynthesis Notes', 'content' => $text], $t);
        same(201, $r['status'], 'create pasted document');
        $doc = $r['json']['data'];
        same('ready', $doc['status'], 'paste ready');
        same('paste', $doc['source'], 'paste source');
        check($doc['charCount'] > 100, 'char count');
        check(str_contains($doc['preview'], 'Photosynthesis'), 'preview has text');
        check(!isset($doc['extractedText']), 'list shape hides full text');
        $state['doc'] = $doc;

        $r = req('GET', '/api/documents/' . $doc['id'], null, $t);
        same(200, $r['status'], 'show document');
        check(str_contains($r['json']['data']['extractedText'], 'Calvin cycle'), 'full text returned');

        // Upload TXT
        $file = $tmp . '/cell-notes.txt';
        file_put_contents($file, "Cell biology notes.\nThe cell membrane controls what enters and leaves the cell.\nMitochondria produce ATP through respiration.\nRibosomes build proteins from amino acids.");
        $r = req('POST', '/api/documents', null, $t, ['multipart' => ['subjectId' => $sid, 'title' => 'Uploaded Cell Notes', 'file' => new CURLFile($file, 'text/plain', 'cell-notes.txt')]]);
        same(201, $r['status'], 'upload txt document: ' . ($r['json']['message'] ?? ''));
        $up = $r['json']['data'];
        same('upload', $up['source'], 'upload source');
        same('ready', $up['status'], 'upload ready');
        same('cell-notes.txt', $up['originalName'], 'original name stored');
        same('Uploaded Cell Notes', $up['title'], 'title used');
        $state['upload'] = $up;

        // Unsupported type
        $bad = $tmp . '/virus.exe';
        file_put_contents($bad, 'MZ not allowed');
        $r = req('POST', '/api/documents', null, $t, ['multipart' => ['subjectId' => $sid, 'file' => new CURLFile($bad, 'application/octet-stream', 'virus.exe')]]);
        same(422, $r['status'], 'exe rejected');
        check(isset($r['json']['errors']['file']), 'file error present');

        // Fake PDF (wrong header)
        $fake = $tmp . '/fake.pdf';
        file_put_contents($fake, 'this is not a pdf');
        $r = req('POST', '/api/documents', null, $t, ['multipart' => ['subjectId' => $sid, 'file' => new CURLFile($fake, 'application/pdf', 'fake.pdf')]]);
        same(422, $r['status'], 'fake pdf rejected');

        // PDF without readable text (simulates scanned PDF) -> stored as failed with clear message
        $scan = $tmp . '/scanned.pdf';
        file_put_contents($scan, "%PDF-1.4\n1 0 obj\n<< /Length 34 >>\nstream\nBT /F1 12 Tf (   ) Tj ET\nendstream\nendobj\n%%EOF");
        $r = req('POST', '/api/documents', null, $t, ['multipart' => ['subjectId' => $sid, 'file' => new CURLFile($scan, 'application/pdf', 'scanned.pdf')]]);
        same(201, $r['status'], 'unreadable pdf stored');
        same('failed', $r['json']['data']['status'], 'scanned pdf marked failed');
        check(str_contains((string) $r['json']['data']['errorMessage'], 'OCR'), 'explains OCR is unsupported');
        $state['failedDoc'] = $r['json']['data'];

        // Text-based PDF
        $pdf = $tmp . '/readable.pdf';
        $content = "BT /F1 12 Tf 72 720 Td (Mitosis is the process of cell division that produces two identical daughter cells.) Tj ET";
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj\n<< /Length " . strlen($content) . " >>\nstream\n{$content}\nendstream\nendobj\n%%EOF");
        $r = req('POST', '/api/documents', null, $t, ['multipart' => ['subjectId' => $sid, 'file' => new CURLFile($pdf, 'application/pdf', 'readable.pdf')]]);
        same(201, $r['status'], 'text pdf stored');
        same('ready', $r['json']['data']['status'], 'text pdf ready');
        check(str_contains($r['json']['data']['preview'], 'Mitosis'), 'pdf text extracted');
        $state['pdfDoc'] = $r['json']['data'];

        // Isolation
        $b = $state['baraka']['token'];
        $r = req('GET', '/api/documents/' . $doc['id'], null, $b);
        same(404, $r['status'], 'other user cannot view document');
        $r = req('GET', '/api/documents/' . $doc['id'] . '', null, $t);
        same(200, $r['status'], 'owner views document');
        $r = req('DELETE', '/api/documents/' . $doc['id'], null, $b);
        same(404, $r['status'], 'other user cannot delete document');

        $r = req('GET', '/api/documents?subjectId=' . $sid . '&search=cell', null, $t);
        same(200, $r['status'], 'document search');
        same(1, count($r['json']['data']), 'search finds uploaded cell notes only');
        same('Uploaded Cell Notes', $r['json']['data'][0]['title'], 'search result title');

        $r = req('GET', '/api/documents?status=failed', null, $t);
        same(1, count($r['json']['data']), 'failed docs filter');
    });

    // ---------- AI status and generation ----------
    test('AI status reports configuration without exposing the key', function () use (&$state) {
        $r = req('GET', '/api/ai/status', null, $state['amina']['token']);
        same(200, $r['status'], 'ai status');
        same(true, $r['json']['data']['configured'], 'configured');
        same('mock-model', $r['json']['data']['model'], 'model name');
        check(!str_contains($r['raw'], 'test-key'), 'api key not exposed');
        $r = req('GET', '/api/ai/status');
        same(401, $r['status'], 'ai status requires auth');
    });

    test('AI rejects documents from another subject or without text', function () use (&$state) {
        $t = $state['amina']['token'];
        $base = ['questionCount' => 4, 'difficulty' => 'medium', 'types' => ['mcq', 'true_false', 'short_answer'], 'durationMinutes' => 15];
        $r = req('POST', '/api/ai/exams', $base + ['subjectId' => $state['subject2']['id'] ?? 9999, 'documentIds' => [$state['doc']['id']]], $t);
        same(404, $r['status'], 'wrong subject rejected');

        $r = req('POST', '/api/ai/exams', $base + ['subjectId' => $state['subject']['id'], 'documentIds' => [$state['doc']['id'], $state['failedDoc']['id']]], $t);
        same(422, $r['status'], 'failed document rejected');
        check(isset($r['json']['errors']['documentIds']), 'documentIds field error');

        $r = req('POST', '/api/ai/exams', ['subjectId' => $state['subject']['id'], 'documentIds' => [$state['doc']['id']], 'questionCount' => 2, 'difficulty' => 'medium', 'types' => ['mcq'], 'durationMinutes' => 15], $t);
        same(422, $r['status'], 'too few questions rejected');
        $r = req('POST', '/api/ai/exams', ['subjectId' => $state['subject']['id'], 'documentIds' => [$state['doc']['id']], 'questionCount' => 5, 'difficulty' => 'extreme', 'types' => ['essay'], 'durationMinutes' => 15], $t);
        same(422, $r['status'], 'invalid difficulty and types rejected');
    });

    test('AI generates a validated draft examination', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('POST', '/api/ai/exams', [
            'subjectId' => $state['subject']['id'], 'documentIds' => [$state['doc']['id'], $state['upload']['id']],
            'questionCount' => 5, 'difficulty' => 'medium', 'types' => ['mcq', 'true_false', 'short_answer'], 'durationMinutes' => 20,
            'title' => 'Photosynthesis Practice Exam',
        ], $t);
        same(201, $r['status'], 'AI exam created: ' . ($r['json']['message'] ?? ''));
        $exam = $r['json']['data'];
        same('draft', $exam['status'], 'starts as draft');
        same('ai', $exam['generationMode'], 'generation mode ai');
        same(5, $exam['questionCount'], 'five questions');
        same(5, count($exam['questions']), 'five question rows');
        same(20, $exam['durationMinutes'], 'duration stored');
        same(6, $exam['totalMarks'], 'total marks: 2 mcq + 2 true/false (1 each) + 1 short answer (2)');
        foreach ($exam['questions'] as $i => $q) {
            same($i + 1, $q['position'], 'positions sequential');
            check(in_array($q['type'], ['mcq', 'true_false', 'short_answer'], true), 'valid type');
            same('', $q['correctAnswer'], 'no correct answer before submission');
            same('', $q['explanation'], 'no explanation before submission');
            if ($q['type'] === 'mcq') {
                same(4, count($q['options']), 'mcq has 4 options');
                same('deterministic', $q['gradingMode'], 'mcq deterministic');
            } elseif ($q['type'] === 'true_false') {
                same(['True', 'False'], $q['options'], 'tf options');
            } else {
                same('ai', $q['gradingMode'], 'short answer ai grading');
            }
        }
        same(['mcq', 'true_false', 'short_answer', 'mcq', 'true_false'], array_column($exam['questions'], 'type'), 'types cycle evenly');
        same('Photosynthesis Practice Exam', $exam['title'], 'custom title stored');
        same([$state['doc']['id'], $state['upload']['id']], $exam['settings']['sourceDocumentIds'], 'settings saved');
        $state['exam'] = $exam;
    });

    test('AI errors are surfaced clearly and never faked', function () use (&$state) {
        $t = $state['amina']['token'];
        $sid = $state['subject']['id'];
        $r = req('POST', '/api/documents', ['subjectId' => $sid, 'title' => 'Quota trigger notes', 'content' => 'FORCE_QUOTA This material triggers a simulated quota error from the AI service for testing.'], $t);
        $quotaDoc = $r['json']['data'];
        $r = req('POST', '/api/documents', ['subjectId' => $sid, 'title' => 'Bad JSON trigger notes', 'content' => 'FORCE_BAD_JSON This material triggers a simulated malformed AI response from the service for testing.'], $t);
        $badDoc = $r['json']['data'];
        $settings = ['subjectId' => $sid, 'questionCount' => 3, 'difficulty' => 'easy', 'types' => ['mcq'], 'durationMinutes' => 10];
        $r = req('POST', '/api/ai/exams', $settings + ['documentIds' => [$quotaDoc['id']]], $t);
        same(429, $r['status'], 'quota error status');
        same('GEMINI_RATE_LIMITED', $r['json']['code'] ?? null, 'quota error code');
        $r = req('POST', '/api/ai/exams', $settings + ['documentIds' => [$badDoc['id']]], $t);
        same(502, $r['status'], 'bad json status');
        same('GEMINI_INVALID_JSON', $r['json']['code'] ?? null, 'bad json error code');
        $r = req('GET', '/api/exams?status=draft', null, $t);
        same(1, count($r['json']['data']), 'failed generations did not create exams');
        $state['quotaDoc'] = $quotaDoc;
        $state['badDoc'] = $badDoc;
    });

    test('study notes generation, listing and deletion', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('POST', '/api/ai/study-notes', ['subjectId' => $state['subject']['id'], 'documentIds' => [$state['doc']['id']]], $t);
        same(201, $r['status'], 'notes created: ' . ($r['json']['message'] ?? ''));
        $note = $r['json']['data'];
        same('ai', $note['generationMode'], 'notes mode ai');
        check(strlen($note['summary']) > 10, 'summary present');
        check(count($note['sections']) >= 1, 'sections present');
        check(count($note['keyTerms']) >= 1, 'key terms present');
        $state['note'] = $note;
        $r = req('GET', '/api/study-notes?subjectId=' . $state['subject']['id'], null, $t);
        same(1, count($r['json']['data']), 'notes listed');
        $r = req('DELETE', '/api/study-notes/' . $note['id'], null, $state['baraka']['token']);
        same(404, $r['status'], 'other user cannot delete note');
        $r = req('DELETE', '/api/study-notes/' . $note['id'], null, $t);
        same(200, $r['status'], 'note deleted');
        $r = req('GET', '/api/study-notes', null, $t);
        same(0, count($r['json']['data']), 'notes list empty');
    });

    // ---------- Manual exam editing, draft lifecycle ----------
    test('manual exam draft, add/edit questions, publish validation', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('POST', '/api/exams', ['title' => 'Manual Quiz', 'subjectId' => $state['subject']['id'], 'difficulty' => 'easy', 'durationMinutes' => 10], $t);
        same(201, $r['status'], 'manual exam created');
        $exam = $r['json']['data'];
        same('manual', $exam['generationMode'], 'manual mode');
        same(0, $exam['questionCount'], 'no questions yet');

        $r = req('POST', '/api/exams/' . $exam['id'] . '/publish', null, $t);
        same(422, $r['status'], 'cannot publish empty exam');
        check(isset($r['json']['errors']['questions']), 'publish error on questions');

        // Answers are not part of a question. The AI writes them after the student submits.
        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions', ['type' => 'mcq', 'questionText' => 'Which gas do plants take in for photosynthesis?', 'options' => ['Oxygen', 'Carbon dioxide', 'Nitrogen'], 'difficulty' => 'easy', 'marks' => 2], $t);
        same(201, $r['status'], 'manual mcq added: ' . ($r['json']['message'] ?? ''));
        $q1 = $r['json']['data'];
        same('', $q1['correctAnswer'], 'mcq has no stored answer');
        same('', $q1['explanation'], 'mcq has no stored explanation');
        same(1, $q1['position'], 'first position');

        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions', ['type' => 'mcq', 'questionText' => 'Which part of the plant absorbs most light?', 'options' => ['Only one option'], 'difficulty' => 'easy', 'marks' => 1], $t);
        same(422, $r['status'], 'mcq needs at least two options');

        $r = req('PUT', '/api/exams/' . $exam['id'] . '/questions/' . $q1['id'], ['type' => 'mcq', 'questionText' => 'Which gas do plants take in for photosynthesis in daylight?', 'options' => ['Oxygen', 'Carbon dioxide', 'Nitrogen'], 'difficulty' => 'easy', 'marks' => 2], $t);
        same(200, $r['status'], 'question updated');
        check(str_contains($r['json']['data']['questionText'], 'daylight'), 'question text saved');

        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions', ['type' => 'true_false', 'questionText' => 'Chlorophyll absorbs light energy.', 'options' => ['True', 'False'], 'difficulty' => 'easy', 'marks' => 1], $t);
        same(201, $r['status'], 'true/false added');
        same(['True', 'False'], $r['json']['data']['options'], 'tf options fixed');

        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions', ['type' => 'short_answer', 'questionText' => 'Name the two stages of photosynthesis.', 'difficulty' => 'easy', 'marks' => 2], $t);
        same(201, $r['status'], 'short answer added');
        $q3 = $r['json']['data'];
        same('ai', $q3['gradingMode'], 'manual short answer uses AI grading mode');

        $r = req('GET', '/api/exams/' . $exam['id'], null, $t);
        same(3, $r['json']['data']['questionCount'], 'three questions');
        same(5, $r['json']['data']['totalMarks'], 'total marks 2+1+2');

        // Delete middle question and check renumbering
        $r = req('DELETE', '/api/exams/' . $exam['id'] . '/questions/' . $q1['id'], null, $t);
        same(200, $r['status'], 'question deleted');
        same([1, 2], array_column($r['json']['data']['questions'], 'position'), 'positions renumbered');
        $state['manualExam'] = $r['json']['data'];
    });

    test('AI draft editing: regenerate single question, regenerate exam, add/delete, regenerate requires AI mode', function () use (&$state) {
        $t = $state['amina']['token'];
        $exam = $state['exam'];
        $target = $exam['questions'][0];
        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions/' . $target['id'] . '/regenerate', null, $t);
        same(200, $r['status'], 'single question regenerated: ' . ($r['json']['message'] ?? ''));
        $after = $r['json']['data'];
        same(5, count($after['questions']), 'question count preserved');
        same($target['id'], $after['questions'][0]['id'], 'same question slot replaced');
        check($after['questions'][0]['questionText'] !== $target['questionText'], 'new question text differs');
        same($target['type'], $after['questions'][0]['type'], 'type preserved');
        same($target['marks'], $after['questions'][0]['marks'], 'marks preserved');
        same($target['difficulty'], $after['questions'][0]['difficulty'], 'difficulty preserved');

        $r = req('POST', '/api/exams/' . $exam['id'] . '/regenerate', null, $t);
        same(200, $r['status'], 'whole exam regenerated: ' . ($r['json']['message'] ?? ''));
        $regen = $r['json']['data'];
        same(5, count($regen['questions']), 'regenerated exam has 5 questions');
        same($exam['settings']['types'], $regen['settings']['types'], 'settings preserved');
        same($exam['durationMinutes'], $regen['durationMinutes'], 'duration preserved');
        same('draft', $regen['status'], 'still a draft');
        $state['exam'] = $regen;

        $r = req('POST', '/api/exams/' . $state['manualExam']['id'] . '/regenerate', null, $t);
        same(422, $r['status'], 'manual exam cannot be AI-regenerated');

        // Other user cannot touch the draft
        $b = $state['baraka']['token'];
        $r = req('GET', '/api/exams/' . $exam['id'], null, $b);
        same(404, $r['status'], 'other user cannot view exam');
        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions', ['type' => 'true_false', 'questionText' => 'Injected question text', 'correctAnswer' => 'True', 'explanation' => 'x', 'difficulty' => 'easy', 'marks' => 1], $b);
        same(404, $r['status'], 'other user cannot add questions');
    });

    test('publish, lock, unpublish and republish', function () use (&$state) {
        $t = $state['amina']['token'];
        $id = $state['exam']['id'];
        $r = req('POST', '/api/exams/' . $id . '/publish', null, $t);
        same(200, $r['status'], 'published: ' . ($r['json']['message'] ?? ''));
        same('published', $r['json']['data']['status'], 'status published');
        same(5, $r['json']['data']['questionCount'], 'questions present at publish');

        $q = $r['json']['data']['questions'][0];
        $r = req('PUT', '/api/exams/' . $id . '/questions/' . $q['id'], ['type' => $q['type'], 'questionText' => $q['questionText'], 'options' => $q['options'], 'correctAnswer' => $q['correctAnswer'], 'explanation' => $q['explanation'], 'difficulty' => $q['difficulty'], 'marks' => $q['marks']], $t);
        same(409, $r['status'], 'published questions are locked');
        same('EXAM_PUBLISHED', $r['json']['code'] ?? null, 'lock code');

        $r = req('POST', '/api/exams/' . $id . '/publish', null, $t);
        same(422, $r['status'], 'double publish rejected');

        $r = req('POST', '/api/exams/' . $id . '/unpublish', null, $t);
        same(200, $r['status'], 'unpublish works before attempts');
        same('draft', $r['json']['data']['status'], 'back to draft');
        $r = req('POST', '/api/exams/' . $id . '/publish', null, $t);
        same(200, $r['status'], 'republished');
        $state['publishedExam'] = $r['json']['data'];

        // Unpublish the manual exam so we can use it for the expiry test
        $r = req('POST', '/api/exams/' . $state['manualExam']['id'] . '/publish', null, $t);
        same(200, $r['status'], 'manual exam published');
        $state['manualExam'] = $r['json']['data'];

        // A draft cannot be attempted
        $r = req('POST', '/api/exams', ['title' => 'Draft Only', 'subjectId' => $state['subject']['id'], 'difficulty' => 'easy', 'durationMinutes' => 10], $t);
        $r = req('POST', '/api/exams/' . $r['json']['data']['id'] . '/attempts', null, $t);
        same(422, $r['status'], 'draft cannot be attempted');
    });

    // ---------- Examination attempt, autosave, grading ----------
    test('start attempt, resume, autosave draft, submit and grade correctly', function () use (&$state) {
        $t = $state['amina']['token'];
        $exam = $state['publishedExam'];
        $r = req('POST', '/api/exams/' . $exam['id'] . '/attempts', null, $t);
        same(201, $r['status'], 'attempt started: ' . ($r['json']['message'] ?? ''));
        $attempt = $r['json']['data'];
        same('in_progress', $attempt['status'], 'in progress');
        same(5, count($attempt['questions']), 'questions returned');
        check(!isset($attempt['questions'][0]['correctAnswer']) && !isset($attempt['questions'][0]['explanation']), 'answers hidden while taking');
        check($attempt['remainingSeconds'] > 0 && $attempt['remainingSeconds'] <= 20 * 60, 'remaining time sane');
        check($attempt['expiresAt'] > gmdate('Y-m-d H:i:s'), 'expiry in the future');

        // Resume returns same attempt
        $r = req('POST', '/api/exams/' . $exam['id'] . '/attempts', null, $t);
        same(200, $r['status'], 'resume returns existing attempt');
        same($attempt['id'], $r['json']['data']['id'], 'same attempt id');

        $questions = $exam['questions'];
        $q0 = $questions[0];
        // Mock answer key: mcq -> second option, true/false -> True.
        $wrong = $q0['options'][0];
        $r = req('PUT', '/api/attempts/' . $attempt['id'] . '/answers/' . $q0['id'], ['answer' => $wrong, 'currentIndex' => 2, 'flagged' => [$q0['id'], 999999]], $t);
        same(200, $r['status'], 'draft saved: ' . ($r['json']['message'] ?? ''));
        same(2, $r['json']['data']['currentIndex'], 'current index saved');
        same([$q0['id']], array_values($r['json']['data']['flagged']), 'only valid flags kept');
        same($wrong, $r['json']['data']['draftAnswers'][(string) $q0['id']], 'draft answer saved');

        $r = req('GET', '/api/attempts/' . $attempt['id'], null, $t);
        same('in_progress', $r['json']['data']['status'], 'still in progress');
        same(2, $r['json']['data']['currentIndex'], 'index survives reload');
        same($wrong, $r['json']['data']['draftAnswers'][(string) $q0['id']], 'draft survives reload');

        $r = req('PUT', '/api/attempts/' . $attempt['id'] . '/answers/999999', ['answer' => 'x'], $t);
        same(404, $r['status'], 'answer for foreign question rejected');

        $r = req('GET', '/api/attempts/' . $attempt['id'] . '/result', null, $t);
        same(409, $r['status'], 'result unavailable before submit');

        // Build final answers: q0 wrong (already draft), q1 correct (submitted body), q2 (short) correct text, q3 unanswered, q4 correct
        $answers = [];
        $expectedMarks = 0;
        $expectedCorrect = 0;
        $expectedIncorrect = 1; // q0
        $expectedUnanswered = 1; // q3 left blank
        // q0 stays wrong -> marks 0
        // q1 (true/false): the mock answer key says True
        $answers[(string) $questions[1]['id']] = 'True';
        $expectedMarks += $questions[1]['marks'];
        $expectedCorrect++;
        // q2 short answer: any non-empty answer gets full marks from the mock marker
        $answers[(string) $questions[2]['id']] = 'Fetch, decode and execute';
        $expectedMarks += $questions[2]['marks'];
        $expectedCorrect++;
        // q3 deliberately omitted (blank)
        // q4 (true/false): True
        $answers[(string) $questions[4]['id']] = 'True';
        $expectedMarks += $questions[4]['marks'];
        $expectedCorrect++;

        $r = req('POST', '/api/attempts/' . $attempt['id'] . '/submit', ['answers' => $answers], $t);
        same(200, $r['status'], 'submitted: ' . ($r['json']['message'] ?? ''));
        $res = $r['json']['data'];
        same('submitted', $res['attempt']['status'], 'attempt submitted');
        same(5, count($res['answers']), 'all questions graded');
        same((float) $expectedMarks, (float) $res['scoreMarks'], 'score marks');
        same($exam['totalMarks'], $res['totalMarks'], 'total marks');
        same($expectedCorrect, $res['correctCount'], 'correct count');
        same($expectedIncorrect, $res['incorrectCount'], 'incorrect count');
        same($expectedUnanswered, $res['unansweredCount'], 'unanswered count');
        $expectedPct = round($expectedMarks / $exam['totalMarks'] * 100, 1);
        same($expectedPct, $res['percentage'], 'percentage');
        check($res['feedback'] !== '', 'feedback present');
        check(str_contains((string) $res['gradingNote'], 'AI assistance'), 'grading note explains AI marking');
        check(str_contains((string) $res['gradingNote'], 'Short-answer') || str_contains((string) $res['gradingNote'], 'short-answer'), 'grading note names short answers');
        $a0 = $res['answers'][0];
        same($wrong, $a0['userAnswer'], 'user answer recorded');
        same(false, $a0['isCorrect'], 'wrong answer flagged');
        same($q0['options'][1], $a0['correctAnswer'], 'generated correct answer shown for review');
        check($a0['explanation'] !== '', 'generated explanation present');
        same('deterministic', $a0['gradingMode'], 'mcq graded deterministically');
        $a2 = $res['answers'][2];
        same('ai', $a2['gradingMode'], 'short answer marked by AI');
        check(strlen((string) $a2['feedback']) > 0, 'ai feedback present');
        check($a2['correctAnswer'] !== '', 'short answer model answer generated');
        $a3 = $res['answers'][3];
        same(null, $a3['userAnswer'], 'unanswered has null answer');
        same(null, $a3['isCorrect'], 'unanswered is null correctness');
        same(0.0, (float) $a3['marksAwarded'], 'unanswered gets zero');
        check($a3['correctAnswer'] !== '', 'answer generated for unanswered question too');
        check(str_contains((string) $res['gradingNote'], 'generated after you submitted'), 'grading note says answers were generated after submit');
        check($res['attempt']['durationSeconds'] >= 0, 'duration recorded');

        // Result retrieval by stable route
        $r = req('GET', '/api/attempts/' . $attempt['id'] . '/result', null, $t);
        same(200, $r['status'], 'result fetched');
        same((float) $expectedMarks, (float) $r['json']['data']['scoreMarks'], 'stored result consistent');

        // Duplicate submission protection: second submit returns same stored result
        $r = req('POST', '/api/attempts/' . $attempt['id'] . '/submit', ['answers' => [(string) $questions[0]['id'] => $questions[0]['correctAnswer']]], $t);
        same(200, $r['status'], 'second submit is idempotent');
        same((float) $expectedMarks, (float) $r['json']['data']['scoreMarks'], 'second submit did not regrade');
        same(false, $r['json']['data']['answers'][0]['isCorrect'], 'second submit did not change answers');

        // Editing after submit is blocked
        $r = req('PUT', '/api/attempts/' . $attempt['id'] . '/answers/' . $q0['id'], ['answer' => $q0['correctAnswer']], $t);
        same(409, $r['status'], 'cannot edit submitted attempt');
        same('ATTEMPT_ALREADY_SUBMITTED', $r['json']['code'] ?? null, 'code for submitted attempt');

        // Result is private
        $r = req('GET', '/api/attempts/' . $attempt['id'] . '/result', null, $state['baraka']['token']);
        same(404, $r['status'], 'other user cannot read result');
        $r = req('GET', '/api/attempts/' . $attempt['id'], null, $state['baraka']['token']);
        same(404, $r['status'], 'other user cannot read attempt');

        $r = req('GET', '/api/exams/' . $exam['id'] . '/attempts', null, $t);
        same(1, count($r['json']['data']), 'attempt listed under exam');
        same($expectedPct, $r['json']['data'][0]['percentage'], 'listed attempt percentage');
        $state['attempt'] = $attempt;
        $state['result'] = $res;
    });

    test('AI marking failure falls back to rule-based marking and says so', function () use (&$state) {
        $t = $state['amina']['token'];
        $exam = $state['publishedExam'];
        $r = req('POST', '/api/exams/' . $exam['id'] . '/attempts', null, $t);
        same(201, $r['status'], 'retake attempt started');
        $attempt = $r['json']['data'];
        check($attempt['id'] !== $state['attempt']['id'], 'new attempt id for retake');
        $shortQ = null;
        foreach ($exam['questions'] as $q) {
            if ($q['type'] === 'short_answer') {
                $shortQ = $q;
                break;
            }
        }
        check($shortQ !== null, 'exam contains a short answer question');
        $answers = [(string) $shortQ['id'] => 'My short answer FORCE_GRADING_FAIL'];
        $r = req('POST', '/api/attempts/' . $attempt['id'] . '/submit', ['answers' => $answers], $t);
        same(200, $r['status'], 'submitted with simulated AI failure');
        $res = $r['json']['data'];
        $row = null;
        foreach ($res['answers'] as $a) {
            if ($a['questionId'] === $shortQ['id']) {
                $row = $a;
            }
        }
        same('deterministic', $row['gradingMode'], 'fallback used deterministic grading');
        check(str_contains((string) $row['feedback'], 'AI marking was unavailable'), 'feedback explains fallback');
        check(str_contains((string) $res['gradingNote'], 'rule-based keyword marking was used for that answer'), 'grading note explains fallback');
        same(4, $res['unansweredCount'], 'four unanswered (only the short answer was attempted)');
        $state['fallbackAttempt'] = $attempt;
    });

    test('expired attempt is submitted automatically and rejects late answers', function () use (&$state, $tmp) {
        $t = $state['amina']['token'];
        $exam = $state['manualExam'];
        $r = req('POST', '/api/exams/' . $exam['id'] . '/attempts', null, $t);
        same(201, $r['status'], 'attempt on manual exam started');
        $attempt = $r['json']['data'];
        // Simulate the clock passing the deadline.
        $pdo = testPdo();
        $pdo->exec("UPDATE exam_attempts SET expires_at = '2000-01-01 00:00:00' WHERE id = " . (int) $attempt['id']);

        $r = req('PUT', '/api/attempts/' . $attempt['id'] . '/answers/' . $exam['questions'][0]['id'], ['answer' => 'Carbon dioxide'], $t);
        same(409, $r['status'], 'late answer rejected');
        same('ATTEMPT_EXPIRED', $r['json']['code'] ?? null, 'expired code');

        $r = req('GET', '/api/attempts/' . $attempt['id'], null, $t);
        same(200, $r['status'], 'attempt readable');
        same('submitted', $r['json']['data']['status'], 'expired attempt auto-submitted');

        $r = req('GET', '/api/attempts/' . $attempt['id'] . '/result', null, $t);
        same(200, $r['status'], 'auto-submitted result available');
        same(0.0, (float) $r['json']['data']['scoreMarks'], 'no credit for unanswered expired attempt');
        same(2, $r['json']['data']['unansweredCount'], 'both questions unanswered');
        $state['expiredAttempt'] = $attempt;
    });

    // ---------- Dashboard and analytics ----------
    test('dashboard reflects real data', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('GET', '/api/dashboard', null, $t);
        same(200, $r['status'], 'dashboard ok');
        $d = $r['json']['data'];
        same(1, $d['counts']['subjects'], 'active subject count');
        same(6, $d['counts']['documents'], 'document count (paste + upload + scanned pdf + readable pdf + 2 trigger docs)');
        same(3, $d['counts']['exams'], 'exam count (AI exam, manual exam, draft-only exam)');
        same(2, $d['counts']['publishedExams'], 'published exams');
        same(1, $d['counts']['draftExams'], 'draft exams');
        same(3, $d['counts']['completedAttempts'], 'completed attempts');
        // Average must equal the mean of the three stored attempt percentages.
        $pdo = testPdo();
        $storedAvg = round((float) $pdo->query("SELECT AVG(percentage) FROM exam_attempts WHERE status = 'submitted'")->fetchColumn(), 1);
        same($storedAvg, $d['averagePercentage'], 'average equals stored mean');
        same(3, count($d['recentResults']), 'recent results');
        check(($d['recentResults'][0]['examTitle'] ?? '') !== '', 'recent result has exam title');
        check(($d['recentResults'][0]['percentage'] ?? null) !== null, 'recent result has percentage');
        check(count($d['recentExams']) === 3, 'recent exams listed');
        check(count($d['activities']) > 0, 'activities listed');
        check(count($d['subjectPerformance']) === 1, 'subject performance aggregated');
        same('Human Physiology', $d['subjectPerformance'][0]['subjectName'], 'subject performance name');
        same(3, $d['subjectPerformance'][0]['attempts'], 'subject attempts');
        check(isset($d['analytics']['headline']) && count($d['analytics']['priorities']) > 0, 'analytics present');
        check(count($d['frequentlyMissed']) >= 1, 'frequently missed concepts computed');
        check(!str_contains($r['raw'], 'password'), 'no sensitive fields in dashboard');

        $r = req('GET', '/api/dashboard', null, $state['baraka']['token']);
        same(0, $r['json']['data']['counts']['subjects'], 'other user dashboard is empty');
        same(null, $r['json']['data']['averagePercentage'], 'other user has no average');
    });

    // ---------- Deletion safety ----------
    test('subjects and exams with results are protected from deletion', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('DELETE', '/api/subjects/' . $state['subject']['id'], null, $t);
        same(409, $r['status'], 'subject with results cannot be deleted');
        same('SUBJECT_HAS_RESULTS', $r['json']['code'] ?? null, 'subject delete code');
        $r = req('POST', '/api/subjects/' . $state['subject']['id'] . '/archive', null, $t);
        same(200, $r['status'], 'archiving instead works');
        $r = req('POST', '/api/subjects/' . $state['subject']['id'] . '/restore', null, $t);
        same(200, $r['status'], 'restored for cleanup');

        $r = req('DELETE', '/api/exams/' . $state['publishedExam']['id'], null, $t);
        same(409, $r['status'], 'exam with attempts cannot be deleted normally');
        same('EXAM_HAS_ATTEMPTS', $r['json']['code'] ?? null, 'exam delete code');
        $r = req('DELETE', '/api/exams/' . $state['publishedExam']['id'] . '/force', null, $state['baraka']['token']);
        same(404, $r['status'], 'other user cannot force delete');
        $r = req('DELETE', '/api/exams/' . $state['publishedExam']['id'] . '/force', null, $t);
        same(200, $r['status'], 'force delete works for owner');
        $r = req('GET', '/api/exams/' . $state['publishedExam']['id'], null, $t);
        same(404, $r['status'], 'force deleted exam is gone');
        $r = req('GET', '/api/attempts/' . $state['attempt']['id'] . '/result', null, $t);
        same(404, $r['status'], 'attempts removed with exam');
    });

    test('answer key failure keeps the attempt open for retry', function () use (&$state) {
        $t = $state['amina']['token'];
        $r = req('POST', '/api/exams', ['title' => 'Answer Key Failure Quiz', 'subjectId' => $state['subject']['id'], 'difficulty' => 'easy', 'durationMinutes' => 10], $t);
        same(201, $r['status'], 'exam created');
        $exam = $r['json']['data'];
        $r = req('POST', '/api/exams/' . $exam['id'] . '/questions', ['type' => 'true_false', 'questionText' => 'FORCE_ANSWER_KEY_FAIL Chlorophyll absorbs light energy.', 'options' => ['True', 'False'], 'difficulty' => 'easy', 'marks' => 1], $t);
        same(201, $r['status'], 'question added');
        $qid = $r['json']['data']['id'];
        $r = req('POST', '/api/exams/' . $exam['id'] . '/publish', null, $t);
        same(200, $r['status'], 'published');
        $r = req('POST', '/api/exams/' . $exam['id'] . '/attempts', null, $t);
        same(201, $r['status'], 'attempt started');
        $attempt = $r['json']['data'];
        $r = req('POST', '/api/attempts/' . $attempt['id'] . '/submit', ['answers' => [(string) $qid => 'True']], $t);
        same(502, $r['status'], 'submit fails while the answer key cannot be generated');
        same('GEMINI_ANSWER_KEY_FAILED', $r['json']['code'] ?? null, 'answer key error code');
        $r = req('GET', '/api/attempts/' . $attempt['id'], null, $t);
        same('in_progress', $r['json']['data']['status'], 'attempt stays open so the student can retry');
        check(!isset($r['json']['data']['questions'][0]['correctAnswer']), 'no answer leaked after the failed submit');
    });

    test('CORS preflight and security headers', function () use ($base) {
        $ch = curl_init($base . '/api/subjects');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'OPTIONS', CURLOPT_HTTPHEADER => ['Origin: http://localhost:3000', 'Access-Control-Request-Method: POST'], CURLOPT_HEADER => true]);
        $raw = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        same(204, $status, 'preflight status');
        check(stripos($raw, 'Access-Control-Allow-Origin:') !== false, 'CORS header present');
        check(stripos($raw, 'Access-Control-Allow-Headers:') !== false && stripos($raw, 'Authorization') !== false, 'Authorization allowed');
    });

    test('login, registration and AI endpoints are rate limited', function () use (&$state, $tmp, $php, $serverDir, $mockBase, $start, $testDriver, $testDb) {
        global $base, $passed, $failed, $failures;
        $port = freePort();
        mkdir($tmp . '/limited-uploads', 0775, true);
        $srv = $start(
            [$php, '-S', "127.0.0.1:{$port}", '-t', $serverDir . '/public', $serverDir . '/public/index.php'],
            $tmp . '/limited.log',
            [
                'DB_PATH' => $tmp . '/limited.sqlite',
                'DB_NAME' => $testDriver === 'mysql' ? $testDb . '_limited' : 'zimamoto',
                'STORAGE_PATH' => $tmp . '/limited-uploads',
                'GEMINI_API_KEY' => 'test-key',
                'GEMINI_MODEL' => 'mock-model',
                'GEMINI_BASE_URL' => $mockBase,
                'RATE_LIMIT_REGISTER' => '2',
                'RATE_LIMIT_LOGIN' => '3',
                'RATE_LIMIT_AI' => '1',
            ]
        );
        $originalBase = $base;
        $base = "http://127.0.0.1:{$port}";
        try {
            for ($i = 0; $i < 80; $i++) {
                if (req('GET', '/api/health')['status'] === 200) {
                    break;
                }
                usleep(100000);
            }
            // Registration: 2 allowed per hour per IP, the third is blocked.
            $r = req('POST', '/api/auth/register', ['name' => 'Rate One', 'email' => 'rate1@example.edu', 'password' => 'secret-pass-1']);
            same(201, $r['status'], 'first registration allowed');
            $token = $r['json']['data']['token'];
            $r = req('POST', '/api/auth/register', ['name' => 'Rate Two', 'email' => 'rate2@example.edu', 'password' => 'secret-pass-1']);
            same(201, $r['status'], 'second registration allowed');
            $r = req('POST', '/api/auth/register', ['name' => 'Rate Three', 'email' => 'rate3@example.edu', 'password' => 'secret-pass-1']);
            same(429, $r['status'], 'third registration rate limited');
            same('RATE_LIMITED', $r['json']['code'] ?? null, 'register rate-limit code');
            check(str_contains((string) $r['json']['message'], 'Too many registration attempts'), 'register message explains limit');
            check((int) ($r['headers']['retry-after'] ?? 0) > 0, 'register Retry-After header present');

            // Login: 3 attempts per 15 minutes per IP, even with correct credentials the 4th is blocked.
            for ($i = 1; $i <= 3; $i++) {
                $r = req('POST', '/api/auth/login', ['email' => 'rate1@example.edu', 'password' => 'wrong-password']);
                same(401, $r['status'], "login attempt {$i} reaches credential check");
            }
            $r = req('POST', '/api/auth/login', ['email' => 'rate1@example.edu', 'password' => 'secret-pass-1']);
            same(429, $r['status'], 'fourth login attempt rate limited');
            same('RATE_LIMITED', $r['json']['code'] ?? null, 'login rate-limit code');
            check(str_contains((string) $r['json']['message'], 'Too many sign-in attempts'), 'login message explains limit');
            check((int) ($r['headers']['retry-after'] ?? 0) > 0, 'login Retry-After header present');

            // AI: 1 generation per hour per user, shared across exam, notes and regenerate endpoints.
            $r = req('POST', '/api/subjects', ['name' => 'Rate Subject'], $token);
            $sid = $r['json']['data']['id'];
            $r = req('POST', '/api/documents', ['subjectId' => $sid, 'title' => 'Rate Notes', 'content' => 'Photosynthesis uses sunlight and carbon dioxide to make glucose and oxygen inside plant chloroplasts. Chlorophyll absorbs the light energy needed for this process.'], $token);
            $docId = $r['json']['data']['id'];
            $aiBody = ['subjectId' => $sid, 'documentIds' => [$docId], 'questionCount' => 3, 'difficulty' => 'easy', 'types' => ['mcq'], 'durationMinutes' => 10];
            $r = req('POST', '/api/ai/exams', $aiBody, $token);
            same(201, $r['status'], 'first AI generation allowed');
            $r = req('POST', '/api/ai/exams', $aiBody, $token);
            same(429, $r['status'], 'second AI generation rate limited');
            same('RATE_LIMITED', $r['json']['code'] ?? null, 'AI rate-limit code');
            check(str_contains((string) $r['json']['message'], 'AI generation limit'), 'AI message explains limit');
            check((int) ($r['headers']['retry-after'] ?? 0) > 0, 'AI Retry-After header present');
            $r = req('POST', '/api/ai/study-notes', ['subjectId' => $sid, 'documentIds' => [$docId]], $token);
            same(429, $r['status'], 'study notes share the AI limit');

            // Another user has a separate AI bucket.
            $r = req('POST', '/api/auth/register', ['name' => 'Rate Blocked', 'email' => 'rate4@example.edu', 'password' => 'secret-pass-1']);
            same(429, $r['status'], 'registration bucket is still exhausted');
        } finally {
            $base = $originalBase;
            if (is_resource($srv[0])) {
                proc_terminate($srv[0]);
                proc_close($srv[0]);
            }
            if (is_resource($srv[2])) {
                fclose($srv[2]);
            }
        }
    });

    test('internal errors do not leak stack traces', function () use (&$state, $tmp) {
        $t = $state['amina']['token'];
        $pdo = testPdo();
        $pdo->exec('DROP TABLE activities');
        $r = req('GET', '/api/dashboard', null, $t);
        same(500, $r['status'], 'server error status');
        check(!str_contains($r['raw'], 'Stack trace') && !str_contains($r['raw'], '/workspace') && !str_contains($r['raw'], 'PDOException'), 'no internals leaked');
        check(isset($r['json']['message']), 'generic message returned');
    });
} finally {
    foreach ([$api, $mock] as $srv) {
        if (is_resource($srv[0])) {
            proc_terminate($srv[0]);
            proc_close($srv[0]);
        }
        if (is_resource($srv[2])) {
            fclose($srv[2]);
        }
    }
    // Cleanup temp files
    if (is_dir($tmp)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getRealPath()) : @unlink($file->getRealPath());
        }
        @rmdir($tmp);
    }
    if ($testDriver === 'mysql' && $testDb !== null) {
        try {
            $rootPdo = new PDO('mysql:host=' . $mysqlHost . ';port=' . $mysqlPort, $mysqlUser, $mysqlPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}`");
            $rootPdo->exec("DROP DATABASE IF EXISTS `{$testDb}_limited`");
        } catch (Throwable) {
            // Best-effort cleanup only.
        }
    }
}

echo "\n{$passed} passed, {$failed} failed\n";
if ($failed > 0) {
    echo "Failures:\n";
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}
