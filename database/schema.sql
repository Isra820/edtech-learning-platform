-- =====================================================================
--  EdTech — schéma PostgreSQL
--  Exécution :  psql -U postgres -d edtech -f database/schema.sql
-- =====================================================================

DROP TABLE IF EXISTS quiz_scores, user_course, lesson_progress,
                     questions, lessons, courses, users CASCADE;

-- Utilisateurs (inscription / connexion). Le mot de passe n'est JAMAIS
-- stocké en clair : seulement son hash (password_hash() de PHP).
CREATE TABLE users (
    id            SERIAL PRIMARY KEY,
    name          VARCHAR(60)  NOT NULL,
    email         VARCHAR(120) NOT NULL UNIQUE,
    password_hash TEXT         NOT NULL,
    role          VARCHAR(10)  NOT NULL DEFAULT 'learner'
                  CHECK (role IN ('learner', 'admin')),
    created_at    TIMESTAMPTZ  NOT NULL DEFAULT now()
);

-- Cours (gérés par l'administrateur)
CREATE TABLE courses (
    id          VARCHAR(40) PRIMARY KEY,           -- ex. "html", "c1a2b3c4"
    ord         BIGSERIAL,                         -- ordre d'affichage
    title       VARCHAR(60)  NOT NULL,
    level       VARCHAR(20)  NOT NULL,
    short       VARCHAR(200) NOT NULL DEFAULT '',
    description VARCHAR(200) NOT NULL DEFAULT '',
    icon        VARCHAR(10),
    cover       VARCHAR(30),
    badge       VARCHAR(20),
    deco        VARCHAR(20)
);

-- Leçons d'un cours. Les chapitres sont stockés en JSONB : [[titre, texte], ...]
CREATE TABLE lessons (
    course_id VARCHAR(40) NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
    idx       INT         NOT NULL,                -- position dans le cours (0, 1, 2...)
    title     VARCHAR(80) NOT NULL,
    minutes   INT         NOT NULL CHECK (minutes BETWEEN 1 AND 600),
    video_url TEXT        NOT NULL DEFAULT '',
    sections  JSONB       NOT NULL,
    PRIMARY KEY (course_id, idx)
);

-- Questions du quiz. Les réponses sont en JSONB : ["rép 1", "rép 2", ...]
CREATE TABLE questions (
    course_id VARCHAR(40) NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
    idx       INT         NOT NULL,
    question  TEXT        NOT NULL,
    options   JSONB       NOT NULL,
    answer    INT         NOT NULL DEFAULT 0,      -- index de la bonne réponse
    explain   TEXT        NOT NULL DEFAULT '',
    PRIMARY KEY (course_id, idx)
);

-- ---------------------------------------------------------------------
--  PROGRESSION (enregistrée par les appels JavaScript -> PHP)
-- ---------------------------------------------------------------------

-- Leçons validées : une ligne = une leçon terminée par un utilisateur
CREATE TABLE lesson_progress (
    user_id      INT         NOT NULL REFERENCES users(id)   ON DELETE CASCADE,
    course_id    VARCHAR(40) NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
    lesson       INT         NOT NULL,
    completed_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, course_id, lesson)
);

-- Dernière position dans chaque cours (leçon + chapitre) -> bouton « Reprendre »
CREATE TABLE user_course (
    user_id    INT         NOT NULL REFERENCES users(id)   ON DELETE CASCADE,
    course_id  VARCHAR(40) NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
    lesson     INT         NOT NULL DEFAULT 0,
    section    INT         NOT NULL DEFAULT 0,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, course_id)
);

-- Scores du quiz
CREATE TABLE quiz_scores (
    user_id    INT         NOT NULL REFERENCES users(id)   ON DELETE CASCADE,
    course_id  VARCHAR(40) NOT NULL REFERENCES courses(id) ON DELETE CASCADE,
    best       INT         NOT NULL,
    last       INT         NOT NULL,
    attempts   INT         NOT NULL DEFAULT 1,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, course_id)
);
