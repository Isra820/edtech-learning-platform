/**
 * api.js — petit utilitaire AJAX (fetch natif) pour parler aux fichiers PHP du dossier api/.
 *
 *   api.get("courses.php")                              -> GET
 *   api.post("progress.php?action=done", { ... })       -> POST (corps JSON)
 *   api.put(...) / api.del(...)                         -> PUT / DELETE
 *
 * Chaque appel renvoie une Promise avec la réponse JSON du serveur.
 * En cas d'erreur (401, 403, 422...), la Promise est rejetée avec un Error
 * dont .message est le texte envoyé par PHP et .status le code HTTP.
 */
const api = (() => {
    async function request(method, url, body) {
        const response = await fetch("api/" + url, {
            method,
            credentials: "same-origin",                      // envoie le cookie de session
            headers: {
                "Content-Type": "application/json",
                "X-Requested-With": "EdTech"                 // exigé par config.php (protection CSRF)
            },
            body: body === undefined ? undefined : JSON.stringify(body)
        });

        let data = null;
        try { data = await response.json(); } catch (error) { /* réponse vide ou non JSON */ }

        if (!response.ok) {
            const error = new Error((data && data.error) || `Erreur ${response.status}`);
            error.status = response.status;
            throw error;
        }
        return data;
    }

    return {
        get: url => request("GET", url),
        post: (url, body = {}) => request("POST", url, body),
        put: (url, body = {}) => request("PUT", url, body),
        del: url => request("DELETE", url)
    };
})();
