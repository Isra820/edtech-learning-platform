<?php
/**
 * auth.php — gestion des utilisateurs et des sessions
 *   GET  auth.php?action=me        -> utilisateur connecté (ou null)
 *   POST auth.php?action=register  -> inscription  {name, email, password}
 *   POST auth.php?action=login     -> connexion    {email, password}
 *   POST auth.php?action=logout    -> déconnexion
 */
require __DIR__ . '/config.php';

$action = $_GET['action'] ?? '';

switch ($action) {

    case 'me':
        json_out(['user' => current_user()]);

    case 'register':
        if (method() !== 'POST') fail(405, 'Méthode non autorisée.');
        $in       = body();
        $name     = trim((string)($in['name'] ?? ''));
        $email    = strtolower(trim((string)($in['email'] ?? '')));
        $password = (string)($in['password'] ?? '');

        // Validation côté serveur (celle du JavaScript ne suffit jamais)
        if (mb_strlen($name) < 2 || mb_strlen($name) > 60) fail(422, 'Le nom doit contenir entre 2 et 60 caractères.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) fail(422, 'Adresse e-mail non valide.');
        if (strlen($password) < 8) fail(422, 'Le mot de passe doit contenir au moins 8 caractères.');

        try {
            $stmt = db()->prepare(
                'INSERT INTO users (name, email, password_hash) VALUES (?, ?, ?) RETURNING id, name, email, role'
            );
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
            $user = $stmt->fetch();
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') fail(409, 'Cette adresse e-mail est déjà utilisée.');  // UNIQUE violée
            throw $e;
        }

        session_regenerate_id(true);          // nouvel identifiant de session (anti « session fixation »)
        $_SESSION['uid'] = $user['id'];
        json_out(['user' => $user], 201);

    case 'login':
        if (method() !== 'POST') fail(405, 'Méthode non autorisée.');
        $in       = body();
        $email    = strtolower(trim((string)($in['email'] ?? '')));
        $password = (string)($in['password'] ?? '');

        $stmt = db()->prepare('SELECT id, name, email, role, password_hash FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        // Même message si l'e-mail n'existe pas ou si le mot de passe est faux.
        if (!$user || !password_verify($password, $user['password_hash'])) {
            fail(401, 'E-mail ou mot de passe incorrect.');
        }

        session_regenerate_id(true);
        $_SESSION['uid'] = $user['id'];
        unset($user['password_hash']);
        json_out(['user' => $user]);

    case 'logout':
        if (method() !== 'POST') fail(405, 'Méthode non autorisée.');
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        json_out(['ok' => true]);

    default:
        fail(404, 'Action inconnue.');
}
