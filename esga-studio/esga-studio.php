<?php
/**
 * Plugin Name: ESGA Studio
 * Description: Héberge l'application ESGA Studio (visuels du club) sur une adresse de votre site et synchronise ses données entre les appareils.
 * Version: 1.2.36
 * Author: ESGA Handball
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) { exit; }

define('ESGA_STUDIO_DIR', plugin_dir_path(__FILE__));

/** Adresse de l'application : https://votre-site/studio/ (modifiable dans Réglages > ESGA Studio). */
function esga_studio_slug() {
    $s = sanitize_title((string) get_option('esga_studio_slug', 'studio'));
    return $s !== '' ? $s : 'studio';
}

if (!function_exists('esga_studio_is_upload')) { function esga_studio_is_upload($p) { return is_uploaded_file($p); } }

/** Emplacement de l'application envoyée depuis les réglages (conservée lors des mises à jour de l'extension). */
function esga_studio_upload_path() {
    $u = wp_upload_dir();
    if (!is_array($u) || !empty($u['error'])) { return ''; }
    return rtrim($u['basedir'], '/') . '/esga-studio/index.html';
}
function esga_studio_app_file() {
    $up = esga_studio_upload_path();
    if ($up !== '' && is_readable($up)) { return $up; }
    return ESGA_STUDIO_DIR . 'app/index.html';
}
/** Enregistre un nouveau fichier HTML de l'application. Retourne true ou un message d'erreur. */
function esga_studio_save_app($tmp, $name, $size) {
    if (strtolower(pathinfo((string) $name, PATHINFO_EXTENSION)) !== 'html') { return 'Le fichier doit être un .html (ESGA_STUDIO.html).'; }
    if ($size <= 0 || $size > 25 * 1024 * 1024) { return 'Fichier vide ou trop volumineux (25 Mo maximum).'; }
    $html = file_get_contents($tmp);
    if ($html === false || strpos($html, '<!--ESGA_WP_CONFIG-->') === false || stripos($html, 'ESGA') === false) {
        return "Ce fichier ne ressemble pas à l'application ESGA Studio. Utilisez le dernier fichier ESGA_STUDIO.html fourni.";
    }
    $dest = esga_studio_upload_path();
    if ($dest === '') { return "Le dossier d'envoi de WordPress est indisponible."; }
    wp_mkdir_p(dirname($dest));
    if (file_put_contents($dest, $html) === false) { return "Écriture impossible dans le dossier d'envois de WordPress."; }
    update_option('esga_studio_app_date', current_time('mysql'), false);
    return true;
}

/** Numéro de version écrit dans un fichier d'application (pour vérifier ce qui est réellement servi). */
function esga_studio_file_version($file) {
    if (!is_readable($file)) { return '—'; }
    $head = (string) file_get_contents($file, false, null, 0, 4000);
    return preg_match('/name="esga-version" content="([^"]+)"/', $head, $m) ? $m[1] : 'inconnue (ancienne version ?)';
}

/** Retourne le HTML de l'application (avec la configuration du site injectée), ou null si l'adresse demandée n'est pas la bonne. */
function esga_studio_page_html($request_uri) {
    $req  = (string) parse_url((string) $request_uri, PHP_URL_PATH);
    $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
    if ($base !== '' && strpos($req, $base) === 0) { $req = substr($req, strlen($base)); }
    if (trim($req, '/') !== esga_studio_slug()) { return null; }
    $file = esga_studio_app_file();
    if (!is_readable($file)) { return null; }
    $cfg  = '<script>window.ESGA_WP=' . wp_json_encode(array('api' => esc_url_raw(rest_url('esga/v1/fb')))) . ';</script>';
    return str_replace('<!--ESGA_WP_CONFIG-->', $cfg, (string) file_get_contents($file));
}

add_action('init', function () {
    if (is_admin()) { return; }
    $html = esga_studio_page_html(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '');
    if ($html === null) { return; }
    status_header(200);
    nocache_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: same-origin');
    echo $html;
    exit;
}, 1);

/* ---------- Stockage des données (même principe que l'API de la base en ligne) ---------- */

function esga_studio_key_ok($k) { return is_string($k) && preg_match('/^esga_[a-z0-9_]{1,60}$/', $k) === 1; }

function esga_studio_resp($data, $status = 200) {
    // WordPress n'envoie aucun corps pour la valeur null : on renvoie false (l'application le traite comme « vide »).
    if ($data === null) { $data = false; }
    $r = rest_ensure_response($data);
    $r->set_status($status);
    $r->header('Cache-Control', 'no-store, max-age=0');
    return $r;
}

add_action('rest_api_init', function () {
    register_rest_route('esga/v1', '/fb/(?P<path>.+)', array(
        'methods'             => 'GET, POST, PUT, PATCH',
        'callback'            => 'esga_studio_rest',
        'permission_callback' => '__return_true',   // protégé par le code d'accès (voir ci-dessous)
    ));
});

/** Limite les essais de code d'accès : 60 erreurs par adresse IP et par quart d'heure. */
function esga_studio_throttle_key() {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    return 'esga_studio_fail_' . md5($ip);
}

function esga_studio_rest($req) {
    $allowed = (string) get_option('esga_studio_ws', '');
    $tkey    = esga_studio_throttle_key();
    $fails   = (int) get_transient($tkey);
    if ($fails >= 60) {
        return new WP_Error('esga_throttled', "Trop d'essais de code d'accès. Réessayez dans quelques minutes.", array('status' => 429));
    }
    if ($allowed === '') {
        return new WP_Error('esga_no_code', "Le code d'accès n'est pas encore défini (Réglages > ESGA Studio).", array('status' => 503));
    }
    $path = trim((string) $req['path'], '/');
    if (substr($path, -5) === '.json') { $path = substr($path, 0, -5); }
    $parts = explode('/', $path);
    if (count($parts) < 2 || $parts[0] !== 'ws' || !hash_equals($allowed, strtolower($parts[1]))) {
        set_transient($tkey, $fails + 1, 15 * MINUTE_IN_SECONDS);
        return new WP_Error('esga_forbidden', "Code d'accès incorrect.", array('status' => 403));
    }
    $sub  = array_slice($parts, 2);
    $meta = get_option('esga_studio_meta', array());
    if (!is_array($meta)) { $meta = array(); }

    if ($req->get_method() === 'GET') {
        if ($sub === array('meta')) { return esga_studio_resp(empty($meta) ? null : (object) $meta); }
        if (count($sub) === 2 && $sub[0] === 'kv' && esga_studio_key_ok($sub[1])) {
            $node = get_option('esga_studio_kv_' . $sub[1], null);
            return esga_studio_resp(is_array($node) ? $node : null);
        }
        return esga_studio_resp(null);
    }

    if (count($sub) === 0) {                       // écriture : { "kv/esga_xxx": {"v": "...", "t": 123}, ... }
        $body = json_decode((string) $req->get_body(), true);
        if (!is_array($body)) { return new WP_Error('esga_bad', 'Corps de requête invalide.', array('status' => 400)); }
        $failed = array();
        foreach ($body as $k => $val) {
            if (strpos((string) $k, 'kv/') !== 0) { continue; }
            $key = substr($k, 3);
            if (!esga_studio_key_ok($key) || !is_array($val) || !isset($val['v'], $val['t']) || !is_string($val['v']) || strlen($val['v']) > 8 * 1024 * 1024) { continue; }
            $t   = (int) $val['t'];
            $cur = isset($meta[$key]) ? (int) $meta[$key] : 0;
            if ($t < $cur) { continue; }           // une version plus récente existe déjà
            $node = array('v' => $val['v'], 't' => $t);
            update_option('esga_studio_kv_' . $key, $node, false);
            if (get_option('esga_studio_kv_' . $key) !== $node) { $failed[] = $key; continue; }   // non enregistré (base de données trop petite ?)
            $meta[$key] = $t;
        }
        update_option('esga_studio_meta', $meta, false);
        if (!empty($failed)) {
            return new WP_Error('esga_store', "Le site n'a pas pu enregistrer : " . implode(', ', $failed) . ' (données trop volumineuses ? allégez les logos).', array('status' => 507));
        }
        return esga_studio_resp(true);
    }
    return esga_studio_resp(null);
}

/* ---------- Page de réglages : Réglages > ESGA Studio ---------- */

add_action('admin_menu', function () {
    add_options_page('ESGA Studio', 'ESGA Studio', 'manage_options', 'esga-studio', 'esga_studio_settings');
});

function esga_studio_settings() {
    if (!current_user_can('manage_options')) { return; }
    $notice = '';
    if (isset($_POST['esga_save']) && check_admin_referer('esga_studio_save')) {
        $code = trim((string) wp_unslash(isset($_POST['esga_code']) ? $_POST['esga_code'] : ''));
        $slug = sanitize_title((string) wp_unslash(isset($_POST['esga_slug']) ? $_POST['esga_slug'] : 'studio'));
        update_option('esga_studio_slug', $slug !== '' ? $slug : 'studio', false);
        if ($code !== '') {
            if (strlen($code) < 8) {
                $notice = '<div class="notice notice-error"><p>Code trop court : 8 caractères minimum (idéalement une phrase).</p></div>';
            } else {
                // Seule l'empreinte du code est conservée (jamais le code lui-même).
                update_option('esga_studio_ws', hash('sha256', 'esga-studio:' . $code), false);
                $notice = '<div class="notice notice-success"><p>Code d\'accès enregistré.</p></div>';
            }
        } else {
            $notice = '<div class="notice notice-success"><p>Réglages enregistrés.</p></div>';
        }
    }
    if (isset($_POST['esga_app_upload']) && check_admin_referer('esga_studio_app')) {
        $f = isset($_FILES['esga_app']) ? $_FILES['esga_app'] : null;
        if (!current_user_can('unfiltered_html')) {
            $notice = '<div class="notice notice-error"><p>Votre compte n\'a pas le droit de publier du HTML brut sur ce site : demandez à un super-administrateur d\'envoyer le fichier.</p></div>';
        } elseif (!$f || (int) $f['error'] !== 0 || !esga_studio_is_upload($f['tmp_name'])) {
            $notice = '<div class="notice notice-error"><p>Aucun fichier reçu (il dépasse peut-être la taille maximale d\'envoi du serveur).</p></div>';
        } else {
            $res = esga_studio_save_app($f['tmp_name'], $f['name'], (int) $f['size']);
            $notice = $res === true
                ? '<div class="notice notice-success"><p>Application mise à jour (n° ' . esc_html(esga_studio_file_version(esga_studio_upload_path())) . '). Rechargez la page de l\'application (Ctrl+F5) pour voir la nouvelle version.</p></div>'
                : '<div class="notice notice-error"><p>' . esc_html($res) . '</p></div>';
        }
    }
    if (isset($_POST['esga_app_reset']) && check_admin_referer('esga_studio_app')) {
        $up = esga_studio_upload_path();
        if ($up !== '' && file_exists($up)) { unlink($up); }
        delete_option('esga_studio_app_date');
        $notice = '<div class="notice notice-success"><p>Retour à la version fournie avec l\'extension.</p></div>';
    }
    $url    = home_url('/' . esga_studio_slug() . '/');
    $has    = get_option('esga_studio_ws', '') !== '';
    $nkeys  = is_array(get_option('esga_studio_meta', array())) ? count(get_option('esga_studio_meta', array())) : 0;
    echo '<div class="wrap"><h1>ESGA Studio</h1>' . $notice;
    echo '<p>Adresse de l\'application : <a href="' . esc_url($url) . '" target="_blank"><strong>' . esc_html($url) . '</strong></a></p>';
    echo '<p>Code d\'accès : <strong>' . ($has ? 'défini ✔' : 'non défini ✖ (la synchronisation est bloquée tant qu\'il n\'est pas défini)') . '</strong> · Éléments synchronisés : ' . intval($nkeys) . '</p>';
    echo '<form method="post">';
    wp_nonce_field('esga_studio_save');
    echo '<table class="form-table"><tr><th><label for="esga_code">Nouveau code d\'accès</label></th>';
    echo '<td><input type="text" id="esga_code" name="esga_code" class="regular-text" autocomplete="off" placeholder="Ex : tigre-bleu-handball-genas-2026">';
    echo '<p class="description">Choisissez une phrase longue et secrète. Les personnes du club la saisissent une seule fois dans l\'application (onglet Données &gt; Synchronisation). Laissez vide pour ne pas le changer.</p></td></tr>';
    echo '<tr><th><label for="esga_slug">Adresse (dossier)</label></th><td><input type="text" id="esga_slug" name="esga_slug" class="regular-text" value="' . esc_attr(esga_studio_slug()) . '">';
    echo '<p class="description">L\'application est servie à l\'adresse : ' . esc_html(home_url('/')) . '<strong>ce-nom</strong>/</p></td></tr></table>';
    echo '<p><button type="submit" name="esga_save" value="1" class="button button-primary">Enregistrer</button></p></form>';

    $up = esga_studio_upload_path();
    $custom = $up !== '' && is_readable($up);
    echo '<hr><h2>Mettre à jour l\'application</h2>';
    echo '<p>Version utilisée : <strong>' . ($custom ? 'fichier envoyé le ' . esc_html((string) get_option('esga_studio_app_date', '')) : 'fournie avec l\'extension') . '</strong> — n° <code>' . esc_html(esga_studio_file_version(esga_studio_app_file())) . '</code> (affiché aussi en haut de l\'application, à côté du titre).</p>';
    echo '<p>Pour publier une nouvelle version, envoyez simplement le dernier fichier <code>ESGA_STUDIO.html</code> : inutile de réinstaller l\'extension. Les données du club sont conservées.</p>';
    echo '<form method="post" enctype="multipart/form-data">';
    wp_nonce_field('esga_studio_app');
    echo '<input type="file" name="esga_app" accept=".html,text/html"> ';
    echo '<button type="submit" name="esga_app_upload" value="1" class="button button-primary">Envoyer la nouvelle version</button> ';
    if ($custom) { echo '<button type="submit" name="esga_app_reset" value="1" class="button" onclick="return confirm(\'Revenir à la version fournie avec l\\\'extension ?\');">Revenir à la version fournie</button>'; }
    echo '</form></div>';
}
