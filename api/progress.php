<?php
/**
 * progress.php — progression de l'utilisateur connecté (appelé par le JavaScript)
 *   GET  progress.php                  -> toute la progression
 *   POST progress.php?action=done      {course, lesson, done}   valider / dévalider une leçon
 *   POST progress.php?action=position  {course, lesson, section}  mémoriser la position
 *   POST progress.php?action=quiz      {course, score}          enregistrer un score de quiz
 *   POST progress.php?action=reset     {course?}                remettre à zéro (un cours, ou tout)
 */
require __DIR__ . '/config.php';

$user = require_login();
$uid  = (int)$user['id'];
$pdo  = db();

// Valide un entier envoyé par le JavaScript
function int_param(array $in, string $key, int $min, int $max): int
{
    $v = $in[$key] ?? null;
    if (!is_int($v) || $v < $min || $v > $max) fail(422, "Paramètre « $key » non valide.");
    return $v;
}

// Vérifie que le cours existe et renvoie son nombre de leçons
function lesson_count(PDO $pdo, string $course): int
{
    $stmt = $pdo->prepare('SELECT count(*) FROM lessons WHERE course_id = ?');
    $stmt->execute([$course]);
    $n = (int)$stmt->fetchColumn();
    if ($n === 0) fail(404, 'Cours introuvable.');
    return $n;
}

/* ---------- Lecture ---------- */
if (method() === 'GET') {
    $done = $position = $quiz = [];
    $last = null;

    $stmt = $pdo->prepare('SELECT course_id, lesson FROM lesson_progress WHERE user_id = ? ORDER BY lesson');
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll() as $r) $done[$r['course_id']][] = (int)$r['lesson'];

    $stmt = $pdo->prepare('SELECT course_id, lesson, section FROM user_course WHERE user_id = ? ORDER BY updated_at DESC');
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll() as $r) {
        $position[$r['course_id']] = ['lesson' => (int)$r['lesson'], 'section' => (int)$r['section']];
        $last ??= ['course' => $r['course_id'], 'lesson' => (int)$r['lesson']];   // la plus récente
    }

    $stmt = $pdo->prepare('SELECT course_id, best, attempts, last FROM quiz_scores WHERE user_id = ?');
    $stmt->execute([$uid]);
    foreach ($stmt->fetchAll() as $r) {
        $quiz[$r['course_id']] = ['best' => (int)$r['best'], 'attempts' => (int)$r['attempts'], 'last' => (int)$r['last']];
    }

    // (object) : un tableau vide doit devenir {} et non [] en JSON
    json_out(['done' => (object)$done, 'position' => (object)$position, 'last' => $last, 'quiz' => (object)$quiz]);
}

if (method() !== 'POST') fail(405, 'Méthode non autorisée.');

$in     = body();
$action = $_GET['action'] ?? '';

switch ($action) {

    case 'done':
        $course = (string)($in['course'] ?? '');
        $count  = lesson_count($pdo, $course);
        $lesson = int_param($in, 'lesson', 0, $count - 1);
        if (!empty($in['done'])) {
            $pdo->prepare('INSERT INTO lesson_progress (user_id, course_id, lesson) VALUES (?, ?, ?)
                           ON CONFLICT DO NOTHING')->execute([$uid, $course, $lesson]);
        } else {
            $pdo->prepare('DELETE FROM lesson_progress WHERE user_id = ? AND course_id = ? AND lesson = ?')
                ->execute([$uid, $course, $lesson]);
        }
        json_out(['ok' => true]);

    case 'position':
        $course  = (string)($in['course'] ?? '');
        $count   = lesson_count($pdo, $course);
        $lesson  = int_param($in, 'lesson', 0, $count - 1);
        $section = int_param($in, 'section', 0, 200);
        $pdo->prepare('INSERT INTO user_course (user_id, course_id, lesson, section) VALUES (?, ?, ?, ?)
                       ON CONFLICT (user_id, course_id)
                       DO UPDATE SET lesson = EXCLUDED.lesson, section = EXCLUDED.section, updated_at = now()')
            ->execute([$uid, $course, $lesson, $section]);
        json_out(['ok' => true]);

    case 'quiz':
        $course = (string)($in['course'] ?? '');
        $count  = lesson_count($pdo, $course);

        $stmt = $pdo->prepare('SELECT count(*) FROM questions WHERE course_id = ?');
        $stmt->execute([$course]);
        $questions = (int)$stmt->fetchColumn();
        $score = int_param($in, 'score', 0, $questions);
        if ($questions === 0) fail(422, 'Ce cours n\'a pas de quiz.');

        // Règle du projet : le quiz est verrouillé tant que toutes les leçons ne sont pas validées
        $stmt = $pdo->prepare('SELECT count(*) FROM lesson_progress WHERE user_id = ? AND course_id = ?');
        $stmt->execute([$uid, $course]);
        if ((int)$stmt->fetchColumn() < $count) fail(403, 'Valide toutes les leçons pour débloquer le quiz.');

        $stmt = $pdo->prepare('INSERT INTO quiz_scores (user_id, course_id, best, last) VALUES (?, ?, ?, ?)
                               ON CONFLICT (user_id, course_id)
                               DO UPDATE SET best = GREATEST(quiz_scores.best, EXCLUDED.best),
                                             last = EXCLUDED.last,
                                             attempts = quiz_scores.attempts + 1,
                                             updated_at = now()
                               RETURNING best, attempts, last');
        $stmt->execute([$uid, $course, $score, $score]);
        $row = $stmt->fetch();
        json_out(['quiz' => ['best' => (int)$row['best'], 'attempts' => (int)$row['attempts'], 'last' => (int)$row['last']]]);

    case 'reset':
        if (!empty($in['course'])) {
            // « Recommencer » un seul cours : leçons validées + position
            $pdo->prepare('DELETE FROM lesson_progress WHERE user_id = ? AND course_id = ?')->execute([$uid, (string)$in['course']]);
            $pdo->prepare('DELETE FROM user_course     WHERE user_id = ? AND course_id = ?')->execute([$uid, (string)$in['course']]);
        } else {
            // « Tout réinitialiser » : tout, y compris les scores
            foreach (['lesson_progress', 'user_course', 'quiz_scores'] as $table) {
                $pdo->prepare("DELETE FROM $table WHERE user_id = ?")->execute([$uid]);
            }
        }
        json_out(['ok' => true]);

    default:
        fail(404, 'Action inconnue.');
}
