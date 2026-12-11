// Génère database/seed.sql à partir de database/data.js (les cours de départ).
// Usage :  node database/generate_seed.js
const fs = require("fs");
const vm = require("vm");
const path = require("path");

const code = fs.readFileSync(path.join(__dirname, "data.js"), "utf8");
const context = {};
vm.createContext(context);
vm.runInContext(code + "\n;globalThis.__COURSES = COURSES;", context);
const courses = context.__COURSES;

const q = value => "'" + String(value ?? "").replace(/'/g, "''") + "'";   // échappe les apostrophes
const json = value => q(JSON.stringify(value)) + "::jsonb";

const out = ["-- Fichier généré par generate_seed.js — ne pas modifier à la main", "BEGIN;"];

for (const c of courses) {
    out.push(`INSERT INTO courses (id, title, level, short, description, icon, cover, badge, deco) VALUES (${[
        c.id, c.title, c.level, c.short, c.description, c.icon, c.cover, c.badge, c.deco].map(q).join(", ")});`);
    c.lessons.forEach((l, i) => out.push(
        `INSERT INTO lessons (course_id, idx, title, minutes, video_url, sections) VALUES (${q(c.id)}, ${i}, ${q(l.title)}, ${l.min}, ${q(l.video)}, ${json(l.sections)});`));
    c.quiz.forEach((k, i) => out.push(
        `INSERT INTO questions (course_id, idx, question, options, answer, explain) VALUES (${q(c.id)}, ${i}, ${q(k.q)}, ${json(k.options)}, ${k.answer}, ${q(k.explain)});`));
}

// Compte administrateur par défaut (à changer après la première connexion !)
//   e-mail : admin@edtech.tn      mot de passe : Admin123!
out.push(`INSERT INTO users (name, email, password_hash, role) VALUES ('Administrateur', 'admin@edtech.tn', ${q(process.argv[2] || "$2y$10$n9dT9OqY2XWPf5tOiKCCxe6L4te7HZ34nsH6EwzQXRUuVO3pvXNly")}, 'admin') ON CONFLICT (email) DO NOTHING;`);
out.push("COMMIT;");

fs.writeFileSync(path.join(__dirname, "seed.sql"), out.join("\n") + "\n");
console.log("seed.sql généré :", courses.length, "cours");
