<?php
/**
 * Wounded Healer — Registration & Client Record API (Namecheap Stellar / cPanel PHP + MySQL)
 *
 * SETUP IN NAMECHEAP cPanel:
 * 1. Open cPanel -> MySQL Databases:
 *    - Create a database (e.g. "yourcpanel_wounded")
 *    - Create a database user & password, and grant ALL PRIVILEGES to the database.
 * 2. Update DB_NAME, DB_USER, DB_PASS, and ADMIN_PASSWORD below.
 * 3. Upload this file (api.php) to your public_html/ folder alongside index.html.
 *    (The "registered_clients" table is created automatically on first request.)
 */

// ==================== CONFIGURATION (EDIT THESE IN cPanel) ====================
define('DB_HOST', 'localhost');
define('DB_NAME', 'YOUR_CPANEL_DB_NAME');
define('DB_USER', 'YOUR_CPANEL_DB_USER');
define('DB_PASS', 'YOUR_CPANEL_DB_PASSWORD');
define('ADMIN_PASSWORD', 'DorcaAdmin@2026'); // Change this to Dorca Madam's private password
// ==============================================================================

$allowedOrigins = [
    'https://woundedheart.in',
    'https://www.woundedheart.in',
    'https://wounded-healer-alpha.vercel.app',
    'http://localhost',
    'http://127.0.0.1'
];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
} else {
    header('Access-Control-Allow-Origin: https://woundedheart.in');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function jsonOut(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function normalizePhone(string $raw): string {
    $digits = preg_replace('/\D+/', '', $raw);
    if (strlen($digits) > 10) {
        return substr($digits, -10);
    }
    return $digits;
}

function getPdo(): PDO {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false
    ]);
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS registered_clients (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(160) NOT NULL DEFAULT '',
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(40) NOT NULL DEFAULT '',
            phone_digits VARCHAR(20) NOT NULL DEFAULT '',
            registration_paid TINYINT(1) NOT NULL DEFAULT 1,
            amount_paid INT NOT NULL DEFAULT 0,
            razorpay_payment_id VARCHAR(120) NOT NULL DEFAULT '',
            appointment_type VARCHAR(120) NOT NULL DEFAULT '',
            requested_time VARCHAR(120) NOT NULL DEFAULT '',
            source VARCHAR(40) NOT NULL DEFAULT 'booking',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_email (email),
            INDEX idx_phone_digits (phone_digits)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    return $pdo;
}

$action = $_GET['action'] ?? '';
$rawInput = file_get_contents('php://input');
$body = json_decode($rawInput ?: '{}', true);
if (!is_array($body)) {
    $body = [];
}

try {
    $pdo = getPdo();
} catch (Throwable $e) {
    jsonOut(['ok' => false, 'error' => 'Database connection failed. Check api.php credentials.'], 500);
}

// 1. Check if a client is already registered (for ₹500 one-time registration waiver)
if ($action === 'check') {
    $contact = trim((string)($_GET['contact'] ?? $body['contact'] ?? ''));
    $email = strtolower(trim((string)($_GET['email'] ?? $body['email'] ?? '')));
    $phoneRaw = trim((string)($_GET['phone'] ?? $body['phone'] ?? ''));

    if ($contact !== '') {
        if (strpos($contact, '@') !== false) {
            $email = strtolower($contact);
        } else {
            $phoneRaw = $contact;
        }
    }
    $phoneDigits = normalizePhone($phoneRaw);

    if ($email === '' && strlen($phoneDigits) < 7) {
        jsonOut(['ok' => true, 'registered' => false]);
    }

    $stmt = null;
    if ($email !== '' && strlen($phoneDigits) >= 7) {
        $stmt = $pdo->prepare('SELECT id, name, email, phone, created_at FROM registered_clients WHERE registration_paid = 1 AND (email = :email OR phone_digits = :phone) ORDER BY id DESC LIMIT 1');
        $stmt->execute([':email' => $email, ':phone' => $phoneDigits]);
    } elseif ($email !== '') {
        $stmt = $pdo->prepare('SELECT id, name, email, phone, created_at FROM registered_clients WHERE registration_paid = 1 AND email = :email ORDER BY id DESC LIMIT 1');
        $stmt->execute([':email' => $email]);
    } else {
        $stmt = $pdo->prepare('SELECT id, name, email, phone, created_at FROM registered_clients WHERE registration_paid = 1 AND phone_digits = :phone ORDER BY id DESC LIMIT 1');
        $stmt->execute([':phone' => $phoneDigits]);
    }

    $row = $stmt->fetch();
    jsonOut([
        'ok' => true,
        'registered' => (bool)$row,
        'clientName' => $row ? $row['name'] : ''
    ]);
}

// 2. Save a newly registered client after Razorpay payment (or intake)
if ($action === 'register' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $name = trim((string)($body['name'] ?? ''));
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $phone = trim((string)($body['phone'] ?? ''));
    $contact = trim((string)($body['contact'] ?? ''));
    if ($contact !== '') {
        if (strpos($contact, '@') !== false && $email === '') {
            $email = strtolower($contact);
        } elseif ($phone === '') {
            $phone = $contact;
        }
    }
    $phoneDigits = normalizePhone($phone);
    $regPaid = !empty($body['registration_paid']) ? 1 : 0;
    $amountPaid = (int)($body['amount_paid'] ?? 0);
    $paymentId = trim((string)($body['razorpay_payment_id'] ?? ''));
    $apptType = trim((string)($body['appointment_type'] ?? ''));
    $reqTime = trim((string)($body['requested_time'] ?? ''));
    $source = trim((string)($body['source'] ?? 'booking'));

    $stmt = $pdo->prepare('
        INSERT INTO registered_clients
        (name, email, phone, phone_digits, registration_paid, amount_paid, razorpay_payment_id, appointment_type, requested_time, source)
        VALUES
        (:name, :email, :phone, :phone_digits, :registration_paid, :amount_paid, :payment_id, :appt_type, :req_time, :source)
    ');
    $stmt->execute([
        ':name' => $name,
        ':email' => $email,
        ':phone' => $phone,
        ':phone_digits' => $phoneDigits,
        ':registration_paid' => $regPaid,
        ':amount_paid' => $amountPaid,
        ':payment_id' => $paymentId,
        ':appt_type' => $apptType,
        ':req_time' => $reqTime,
        ':source' => $source
    ]);

    jsonOut(['ok' => true, 'id' => (int)$pdo->lastInsertId()]);
}

// 3. Admin-only list for Dorca Madam (password protected, never visible to public)
if ($action === 'admin_list' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass = (string)($body['password'] ?? '');
    if (!hash_equals(ADMIN_PASSWORD, $pass)) {
        jsonOut(['ok' => false, 'error' => 'Incorrect admin password.'], 403);
    }

    $rows = $pdo->query('SELECT id, name, email, phone, registration_paid, amount_paid, razorpay_payment_id, appointment_type, requested_time, source, created_at FROM registered_clients ORDER BY id DESC LIMIT 1000')->fetchAll();
    $stats = $pdo->query('SELECT COUNT(*) AS total_records, SUM(CASE WHEN registration_paid = 1 THEN 1 ELSE 0 END) AS total_registered, COALESCE(SUM(amount_paid), 0) AS total_amount FROM registered_clients')->fetch();

    jsonOut([
        'ok' => true,
        'stats' => [
            'total_records' => (int)($stats['total_records'] ?? 0),
            'total_registered' => (int)($stats['total_registered'] ?? 0),
            'total_amount' => (int)($stats['total_amount'] ?? 0)
        ],
        'clients' => $rows
    ]);
}

// 4. Admin-only CSV export for Excel
if ($action === 'admin_export' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass = (string)($_POST['password'] ?? $body['password'] ?? '');
    if (!hash_equals(ADMIN_PASSWORD, $pass)) {
        jsonOut(['ok' => false, 'error' => 'Incorrect admin password.'], 403);
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="wounded-healer-registrations.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Name', 'Email', 'Phone', 'Registration Paid', 'Amount Paid (INR)', 'Razorpay Payment ID', 'Appointment Type', 'Requested Time', 'Source', 'Date']);
    $stmt = $pdo->query('SELECT id, name, email, phone, registration_paid, amount_paid, razorpay_payment_id, appointment_type, requested_time, source, created_at FROM registered_clients ORDER BY id DESC');
    while ($r = $stmt->fetch()) {
        fputcsv($out, [
            $r['id'],
            $r['name'],
            $r['email'],
            $r['phone'],
            $r['registration_paid'] ? 'Yes' : 'No',
            $r['amount_paid'],
            $r['razorpay_payment_id'],
            $r['appointment_type'],
            $r['requested_time'],
            $r['source'],
            $r['created_at']
        ]);
    }
    fclose($out);
    exit;
}

jsonOut(['ok' => false, 'error' => 'Invalid action.'], 400);
