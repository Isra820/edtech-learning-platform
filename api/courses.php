<?php
/**
 * courses.php — catalogue des cours
 *   GET    courses.php          -> tous les cours (avec leçons et quiz)   [connecté]
 *   POST   courses.php          -> ajouter un cours                       [admin]
 *   PUT    courses.php?id=XXX   -> modifier un cours                      [admin]
 *   DELETE courses.php?id=XXX   -> supprimer un cours                     [admin]
 */
require __DIR__ . '/config.php';

/* ---------- Lecture : construit le même format que l'ancien tableau COURSES de data.js ---------- */
function fetch_courses(?string $onlyId = null): array
{
    $pdo   = db();
    $where = $onlyId !== null ? 'WHERE id = ?' : '';
    $args  = $onlyId !== null ? [$onlyId] : [];

    $stmt = $pdo->prepare("SELECT id, title, level, short, description, icon, cover, badge, deco
                           FROM courses $where ORDER BY ord");
    $stmt->execute($args);
    $courses = [];
    foreach ($stmt->fetchAll() as $c) {
        $c['lessons'] = [];
        $c['quiz']    = [];
        $courses[$c['id']] = $c;
    }
    if (!$courses) return [];

    $ids = array_keys($courses);
    $in  = implode(',', array_fill(0, count($ids), '?'));

    $stmt = $pdo->prepare("SELECT course_id, title, minutes, video_url, sections
                           FROM lessons WHERE course_id IN ($in) ORDER BY course_id, idx");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $l) {
        $courses[$l['course_id']]['lessons'][] = [
            'title'    => $l['title'],
            'min'      => (int)$l['minutes'],
            'video'    => $l['video_url'],
            'sections' => json_decode($l['sections'], true),
        ];
    }

    $stmt = $pdo->prepare("SELECT course_id, question, options, answer, explain
                           FROM questions WHERE course_id IN ($in) ORDER BY course_id, idx");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $q) {
        $courses[$q['course_id']]['quiz'][] = [
            'q'       => $q['question'],
            'options' => json_decode($q['options'], true),
            'answer'  => (int)$q['answer'],
            'explain' => $q['explain'],
        ];
    }
    return array_values($courses);
}

/* ---------- Validation (mêmes règles que le formulaire JavaScript) ---------- */
function text_of($value, int $min, int $max, string $message): string
{
    $s = is_string($value) ? trim($value) : '';
    $n = mb_strlen($s);
    if ($n < $min || $n > $max) fail(422, $message);
    return $s;
}

function validate_course(array $in): array
{
    $course = [
        'title'       => text_of($in['title'] ?? null, 3, 60, 'Le titre doit contenir entre 3 et 60 caractères.'),
        'level'       => (string)($in['level'] ?? ''),
        'description' => text_of($in['description'] ?? null, 10, 200, 'La description doit contenir entre 10 et 200 caractères.'),
        'lessons'     => [],
        'quiz'        => [],
    ];
    if (!in_array($course['level'], ['Débutant', 'Intermédiaire', 'Avancé'], true)) fail(422, 'Niveau non valide.');

    $lessons = $in['lessons'] ?? null;
    if (!is_array($lessons) || count($lessons) < 1 || count($lessons) > 50) fail(422, 'Ajoute entre 1 et 50 leçons.');
    foreach ($lessons as $l) {
        if (!is_array($l)) fail(422, 'Leçon non valide.');
        $video = trim((string)($l['video'] ?? ''));
        if ($video !== '' && !preg_match('#^https://(www\.)?(youtube\.com|youtu\.be)/#', $video)) fail(422, 'Lien YouTube non valide.');
        $minutes = $l['min'] ?? 20;
        if (!is_int($minutes) || $minutes < 1 || $minutes > 600) fail(422, 'Durée de leçon non valide.');

        $sections = [];
        foreach (($l['sections'] ?? []) as $s) {
            if (!is_array($s) || count($s) < 2) fail(422, 'Chapitre non valide.');
            $sections[] = [
                text_of($s[0], 1, 80, 'Chaque chapitre a besoin d\'un titre (80 caractères max).'),
                text_of($s[1], 1, 5000, 'Chaque chapitre a besoin d\'un contenu (5000 caractères max).'),
            ];
        }
        if (!$sections) fail(422, 'Chaque leçon a besoin d\'au moins un chapitre.');

        $course['lessons'][] = [
            'title'    => text_of($l['title'] ?? null, 1, 80, 'Chaque leçon a besoin d\'un titre (80 caractères max).'),
            'min'      => $minutes,
            'video'    => $video,
            'sections' => $sections,
        ];
    }

    foreach (($in['quiz'] ?? []) as $q) {
        if (!is_array($q) || !is_array($q['options'] ?? null)) fail(422, 'Question non valide.');
        $options = array_values(array_map(fn($o) => text_of($o, 1, 100, 'Chaque réponse doit contenir 1 à 100 caractères.'), $q['options']));
        if (count($options) < 2 || count($options) > 6) fail(422, 'Une question a entre 2 et 6 réponses.');
        $answer = $q['answer'] ?? 0;
        if (!is_int($answer) || $answer < 0 || $answer >= count($options)) fail(422, 'Bonne réponse non valide.');
        $course['quiz'][] = [
            'q'       => text_of($q['q'] ?? null, 1, 300, 'Chaque question doit contenir 1 à 300 caractères.'),
            'options' => $options,
            'answer'  => $answer,
            'explain' => mb_substr(trim((string)($q['explain'] ?? '')), 0, 300),
        ];
    }
    return $course;
}

// Écrit les leçons et les questions d'un cours (utilisé par l'ajout ET la modification)
function insert_children(PDO $pdo, string $id, array $course): void
{
    $lesson = $pdo->prepare('INSERT INTO lessons (course_id, idx, title, minutes, video_url, sections)
                             VALUES (?, ?, ?, ?, ?, CAST(? AS jsonb))');
    foreach ($course['lessons'] as $i => $l) {
        $lesson->execute([$id, $i, $l['title'], $l['min'], $l['video'], json_encode($l['sections'], JSON_UNESCAPED_UNICODE)]);
    }
    $question = $pdo->prepare('INSERT INTO questions (course_id, idx, question, options, answer, explain)
                               VALUES (?, ?, ?, CAST(? AS jsonb), ?, ?)');
    foreach ($course['quiz'] as $i => $q) {
        $question->execute([$id, $i, $q['q'], json_encode($q['options'], JSON_UNESCAPED_UNICODE), $q['answer'], $q['explain']]);
    }
}

/* ---------- Routage selon la méthode HTTP ---------- */
switch (method()) {

    case 'GET':
        require_login();
        json_out(['courses' => fetch_courses()]);

    case 'POST':
        require_admin();
        $course = validate_course(body());
        $id  = 'c' . bin2hex(random_bytes(4));          // identifiant unique, utilisable dans l'URL
        $pdo = db();
        $pdo->beginTransaction();                        // tout ou rien
        $pdo->prepare("INSERT INTO courses (id, title, level, short, description, icon, badge, deco)
                       VALUES (?, ?, ?, ?, ?, '★', 'NOUVEAU', 'COURS')")
            ->execute([$id, $course['title'], $course['level'], $course['description'], $course['description']]);
        insert_children($pdo, $id, $course);
        $pdo->commit();
        json_out(['course' => fetch_courses($id)[0]], 201);

    case 'PUT':
        require_admin();
        $id = (string)($_GET['id'] ?? '');
        $course = validate_course(body());
        $pdo = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('UPDATE courses SET title = ?, level = ?, short = ?, description = ? WHERE id = ?');
        $stmt->execute([$course['title'], $course['level'], $course['description'], $course['description'], $id]);
        if ($stmt->rowCount() === 0) { $pdo->rollBack(); fail(404, 'Cours introuvable.'); }

        // On remplace les leçons et les questions par la nouvelle version
        $pdo->prepare('DELETE FROM lessons   WHERE course_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM questions WHERE course_id = ?')->execute([$id]);
        insert_children($pdo, $id, $course);

        // On nettoie les progressions devenues impossibles (leçon ou score hors limites)
        $nl = count($course['lessons']);
        $nq = count($course['quiz']);
        $pdo->prepare('DELETE FROM lesson_progress WHERE course_id = ? AND lesson >= ?')->execute([$id, $nl]);
        $pdo->prepare('UPDATE user_course SET lesson = 0, section = 0 WHERE course_id = ? AND lesson >= ?')->execute([$id, $nl]);
        $pdo->prepare('DELETE FROM quiz_scores WHERE course_id = ? AND (best > ? OR last > ?)')->execute([$id, $nq, $nq]);
        $pdo->commit();
        json_out(['course' => fetch_courses($id)[0]]);

    case 'DELETE':
        require_admin();
        $stmt = db()->prepare('DELETE FROM courses WHERE id = ?');   // ON DELETE CASCADE supprime leçons, quiz, progression
        $stmt->execute([(string)($_GET['id'] ?? '')]);
        if ($stmt->rowCount() === 0) fail(404, 'Cours introuvable.');
        json_out(['ok' => true]);

    default:
        fail(405, 'Méthode non autorisée.');
}
