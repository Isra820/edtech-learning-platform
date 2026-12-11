<?php
/**
 * config.php — inclus au début de chaque fichier de l'API.
 *  - connexion PostgreSQL (PDO)
 *  - démarrage de la session
 *  - petites fonctions utilitaires (réponses JSON, droits d'accès)
 */
declare(strict_types=1);

/* ---------- 1. Paramètres de la base ---------- */
const DB_HOST = 'localhost';
const DB_PORT = '5432';
const DB_NAME = 'edtech';
const DB_USER = 'postgres';
const DB_PASS = '';   

/* ---------- 2. Réponses JSON ---------- */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function json_out($data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(int $status, string $message): never
{
    json_out(['error' => $message], $status);
}

// Toute erreur inattendue (base arrêtée, bug...) -> réponse JSON propre, sans détails techniques.
set_exception_handler(function (Throwable $e) {
    error_log('[EdTech] ' . $e->getMessage());
    fail(500, 'Erreur du serveur.');
});

/* ---------- Compatibilité : si l'extension mbstring n'est pas activée ---------- */
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s): int { return (int)preg_match_all('/./su', $s); }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $length = null): string {
        return implode('', array_slice(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [], $start, $length));
    }
}

/* ---------- 3. Connexion à PostgreSQL ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s;options='--client_encoding=UTF8'", DB_HOST, DB_PORT, DB_NAME);
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,   // erreurs SQL -> exceptions
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,                    // vraies requêtes préparées
        ]);
    }
    return $pdo;
}

/* ---------- 4. Session ---------- */
session_set_cookie_params([
    'httponly' => true,          // le cookie n'est pas lisible par JavaScript
    'samesite' => 'Lax',         // protège contre les requêtes venant d'un autre site
    'secure'   => !empty($_SERVER['HTTPS']),
]);
session_start();

/* ---------- 5. Requête entrante ---------- */
function method(): string
{
    return $_SERVER['REQUEST_METHOD'];
}

// Pour POST / PUT / DELETE : on exige l'en-tête envoyé par js/api.js.
// Un autre site ne peut pas l'ajouter sans autorisation (protection CSRF simple).
if (method() !== 'GET' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'EdTech') {
    fail(403, 'Requête refusée.');
}

// Corps de la requête (JSON) sous forme de tableau PHP.
function body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) return [];
    $data = json_decode($raw, true);
    if (!is_array($data)) fail(400, 'JSON invalide.');
    return $data;
}

/* ---------- 6. Utilisateur connecté / droits ---------- */
function current_user(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    $stmt = db()->prepare('SELECT id, name, email, role FROM users WHERE id = ?');
    $stmt->execute([$_SESSION['uid']]);
    return $stmt->fetch() ?: null;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) fail(401, 'Connecte-toi pour continuer.');
    return $user;
}

function require_admin(): array
{
    $user = require_login();
    if ($user['role'] !== 'admin') fail(403, 'Accès réservé à l\'administrateur.');
    return $user;
}
