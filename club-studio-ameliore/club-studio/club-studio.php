<?php
/**
 * Plugin Name: Clubify
 * Description: Visuels Instagram pour clubs sportifs, partagés entre téléphones. Gère plusieurs clubs, essais gratuits, abonnements Stripe (carte ou prélèvement SEPA) et blocage à l'expiration.
 * Version: 3.1.0
 * Requires PHP: 7.4
 */
if (!defined('ABSPATH')) exit;

const CS_OPT = 'club_studio_clubs';
const CS_SET = 'clubify_settings';
const CS_MAX = 8000000;

/* ================= Réglages ================= */
function cs_set($k = null) {
    $d = ['sk' => '', 'whsec' => '', 'price_month' => '', 'price_year' => '', 'label_month' => '9 € / mois', 'label_year' => '90 € / an',
          'trial' => 15, 'grace' => 3, 'from' => '', 'cgu' => '', 'contact' => '', 'home' => 0];
    $s = get_option(CS_SET, []);
    $s = is_array($s) ? array_merge($d, $s) : $d;
    if (defined('CLUBIFY_STRIPE_SECRET') && CLUBIFY_STRIPE_SECRET) $s['sk'] = CLUBIFY_STRIPE_SECRET;
    if (defined('CLUBIFY_STRIPE_WEBHOOK_SECRET') && CLUBIFY_STRIPE_WEBHOOK_SECRET) $s['whsec'] = CLUBIFY_STRIPE_WEBHOOK_SECRET;
    return $k === null ? $s : ($s[$k] ?? '');
}
function cs_stripe_ready() {
    return cs_set('sk') !== '' && (cs_set('price_month') !== '' || cs_set('price_year') !== '');
}

/* ================= Clubs ================= */
function cs_clubs() {
    $c = get_option(CS_OPT, null);
    if (!is_array($c)) {
        $c = [];
        $old = (string) get_option('club_studio_code', '');
        if ($old !== '') {
            $c['default'] = ['name' => get_bloginfo('name'), 'admin' => $old, 'view' => '', 'exp' => ''];
            $od = get_option('club_studio_data', null);
            if (is_array($od)) update_option('club_studio_d_default', $od, false);
            update_option(CS_OPT, $c, false);
        }
    }
    return $c;
}
function cs_save($all) { update_option(CS_OPT, $all, false); }
function cs_new_club($name, $email, $exp) {
    return ['name' => $name, 'admin' => wp_generate_password(10, false), 'view' => wp_generate_password(10, false), 'exp' => $exp,
            'email' => $email, 'cust' => '', 'sub' => '', 'paid' => false, 'remind' => '', 'created' => gmdate('Y-m-d')];
}
function cs_app_url($slug) { return add_query_arg(['club_studio' => 1, 'club' => $slug], home_url('/')); }

/* ================= E-mails ================= */
function cs_mail($to, $subject, $body) {
    if (!is_email($to)) return false;
    $h = [];
    $from = cs_set('from');
    if ($from !== '' && is_email($from)) $h[] = 'From: Clubify <' . $from . '>';
    return wp_mail($to, $subject, $body, $h);
}
function cs_fdate($d) {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $d, $m) ? $m[3] . '/' . $m[2] . '/' . $m[1] : '';
}
function cs_welcome($slug, $c) {
    $b = "Bonjour,\n\nVotre essai gratuit de " . (int) cs_set('trial') . " jours sur Clubify démarre.\n\n"
       . 'Club : ' . $c['name'] . "\n"
       . 'Lien de l\'application : ' . cs_app_url($slug) . "\n"
       . 'Code dirigeant (tout modifier, à garder pour vous) : ' . $c['admin'] . "\n"
       . 'Code coach (lecture seule, à partager avec vos coachs) : ' . $c['view'] . "\n\n"
       . 'Votre essai est valable jusqu\'au ' . cs_fdate($c['exp']) . ".\n"
       . "Pour continuer ensuite : ouvrez l'application, onglet « Mon club », puis « S'abonner ».\n\n"
       . "Moins de com’, plus de sport.\nClubify";
    cs_mail($c['email'], 'Bienvenue sur Clubify : votre essai gratuit', $b);
}

/* ================= API REST ================= */
add_action('rest_api_init', function () {
    register_rest_route('clubstudio/v1', '/state', [
        ['methods' => 'GET',  'callback' => 'cs_get',  'permission_callback' => 'cs_perm'],
        ['methods' => 'POST', 'callback' => 'cs_post', 'permission_callback' => 'cs_perm'],
    ]);
    foreach (['checkout' => 'cs_checkout', 'portal' => 'cs_portal', 'stripe' => 'cs_webhook', 'login' => 'cs_login', 'recover' => 'cs_recover'] as $r => $cb) {
        register_rest_route('clubstudio/v1', '/' . $r, [['methods' => 'POST', 'callback' => $cb, 'permission_callback' => '__return_true']]);
    }
});

/* Renvoie [slug, rôle] ou une erreur (404 club inconnu, 403 code, 402 expiré, 429 trop d'essais). */
function cs_ctx(WP_REST_Request $req, $ignoreExp = false) {
    $ip    = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $key   = 'cs_fail_' . md5($ip);
    $fails = (int) get_transient($key);
    if ($fails >= 20) return new WP_Error('cs_locked', 'Trop d\'essais, réessayez dans 10 minutes.', ['status' => 429]);
    $slug = sanitize_key((string) $req->get_param('club'));
    $all  = cs_clubs();
    if ($slug === '' || !isset($all[$slug])) return new WP_Error('cs_club', 'Club inconnu.', ['status' => 404]);
    $c = $all[$slug];
    $given = (string) $req->get_header('x_club_code');
    $adm = (string) ($c['admin'] ?? '');
    $vw  = (string) ($c['view'] ?? '');
    $role = '';
    if ($given !== '' && $adm !== '' && hash_equals($adm, $given)) $role = 'admin';
    elseif ($given !== '' && $vw !== '' && hash_equals($vw, $given)) $role = 'view';
    if ($role === '') {
        set_transient($key, $fails + 1, 600);
        return new WP_Error('cs_code', 'Code incorrect.', ['status' => 403]);
    }
    $exp = (string) ($c['exp'] ?? '');
    if (!$ignoreExp && $exp !== '' && $exp < gmdate('Y-m-d')) return new WP_Error('cs_exp', 'Abonnement expiré.', ['status' => 402]);
    return [$slug, $role];
}
function cs_perm(WP_REST_Request $req) {
    $x = cs_ctx($req);
    return is_wp_error($x) ? $x : true;
}
function cs_get(WP_REST_Request $req) {
    $x = cs_ctx($req);
    if (is_wp_error($x)) return $x;
    $c = cs_clubs()[$x[0]];
    $s = get_option('club_studio_d_' . $x[0], null);
    return [
        'rev'  => is_array($s) ? (int) ($s['rev'] ?? 0) : 0,
        'data' => is_array($s) ? ($s['data'] ?? null) : null,
        'role' => $x[1],
        'billing' => ['on' => cs_stripe_ready(), 'exp' => (string) ($c['exp'] ?? ''), 'paid' => !empty($c['paid']),
                      'month' => cs_set('label_month'), 'year' => cs_set('label_year')],
    ];
}

function cs_clean_data($in) {
    if (!is_array($in) || !isset($in['D']) || !is_array($in['D'])) return null;
    $D = [];
    foreach (['name', 'city', 'hall', 'foot', 'font', 'bg', 'shape', 'sport', 'rme', 'pme'] as $k) {
        $D[$k] = isset($in['D'][$k]) && is_scalar($in['D'][$k]) ? mb_substr((string) $in['D'][$k], 0, 120) : '';
    }
    foreach (['c1', 'c2', 'c3', 'c4'] as $k) {
        $D[$k] = isset($in['D'][$k]) && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $in['D'][$k]) ? $in['D'][$k] : '#000000';
    }
    foreach (['logo', 'bgimg'] as $k) {
        $D[$k] = isset($in['D'][$k]) && is_string($in['D'][$k]) && strpos($in['D'][$k], 'data:image/') === 0 ? $in['D'][$k] : '';
    }
    $D['rmbg'] = !empty($in['D']['rmbg']);
    $tpl = [];
    if (isset($in['D']['tpl']) && is_array($in['D']['tpl'])) {
        foreach (['match', 'result'] as $t) {
            foreach (['post', 'story'] as $f) {
                $k = $t . '_' . $f;
                $x = $in['D']['tpl'][$k] ?? null;
                if (!is_array($x) || !isset($x['img']) || !is_string($x['img']) || strpos($x['img'], 'data:image/') !== 0) continue;
                $fields = [];
                if (isset($x['f']) && is_array($x['f'])) {
                    foreach ($x['f'] as $fk => $fv) {
                        if (!is_string($fk) || !preg_match('/^[a-z0-9]{1,8}$/', $fk) || !is_array($fv)) continue;
                        $fields[$fk] = [
                            'on' => !empty($fv['on']),
                            'x'  => (int) ($fv['x'] ?? 0),
                            'y'  => (int) ($fv['y'] ?? 0),
                            's'  => (int) ($fv['s'] ?? 50),
                            'c'  => (isset($fv['c']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $fv['c'])) ? $fv['c'] : '#ffffff',
                            'r'  => max(-180, min(180, (int) ($fv['r'] ?? 0))),
                            'sh' => !empty($fv['sh']) ? 1 : 0,
                            'mj' => !empty($fv['mj']) ? 1 : 0,
                        ];
                        if (isset($fv['fn']) && is_string($fv['fn']) && preg_match('/^(g:[A-Za-z0-9 ]{1,40}|[a-z]{1,10})$/', $fv['fn'])) $fields[$fk]['fn'] = $fv['fn'];
                        if (isset($fv['txt']) && is_string($fv['txt'])) $fields[$fk]['txt'] = mb_substr($fv['txt'], 0, 80);
                    }
                }
                $zones = [];
                if (isset($x['z']) && is_array($x['z'])) {
                    foreach (array_slice($x['z'], 0, 20) as $zv) {
                        if (!is_array($zv) || !isset($zv['k']) || !preg_match('/^[a-z0-9]{1,8}$/', (string) $zv['k'])) continue;
                        $zz = [
                            'id' => preg_replace('/[^a-z0-9]/', '', strtolower((string) ($zv['id'] ?? ''))) ?: substr(md5(uniqid('', true)), 0, 8),
                            'k'  => (string) $zv['k'],
                            'x'  => (int) ($zv['x'] ?? 0), 'y' => (int) ($zv['y'] ?? 0),
                            'w'  => (int) ($zv['w'] ?? 0), 'h' => (int) ($zv['h'] ?? 0),
                            'mj' => empty($zv['mj']) && isset($zv['mj']) ? 0 : 1,
                            's'  => max(50, min(140, (int) ($zv['s'] ?? 100))),
                        ];
                        if (isset($zv['c']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $zv['c'])) $zz['c'] = $zv['c'];
                        $zones[] = $zz;
                    }
                }
                $tpl[$k] = ['img' => $x['img'], 'f' => (object) $fields, 'm' => (($x['m'] ?? '') === 'z') ? 'z' : 'f', 'z' => $zones];
            }
        }
    }
    $D['tpl'] = (object) $tpl;
    $hex = function ($v, $d = '#000000') { return (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v)) ? $v : $d; };
    $cleanCrea = function ($src) use ($hex) {
    $crea = [];
    if (is_array($src)) {
        foreach (array_slice($src, 0, 30) as $cr) {
            if (!is_array($cr)) continue;
            $bg = (isset($cr['bg']) && is_array($cr['bg'])) ? $cr['bg'] : [];
            $c = [
                'id'  => preg_replace('/[^a-z0-9]/', '', strtolower((string) ($cr['id'] ?? ''))) ?: substr(md5(uniqid('', true)), 0, 8),
                'n'   => mb_substr((string) ($cr['n'] ?? 'Sans titre'), 0, 40),
                'ts'  => (int) ($cr['ts'] ?? 0),
                'fmt' => in_array($cr['fmt'] ?? '', ['post', 'story', 'sq'], true) ? $cr['fmt'] : 'post',
                'bg'  => ['c1' => $hex($bg['c1'] ?? '', '#0a1a4a'), 'c2' => $hex($bg['c2'] ?? '', '#1c3faa'), 'ang' => (int) ($bg['ang'] ?? 0), 'none' => !empty($bg['none']) ? 1 : 0],
                'L'   => [],
            ];
            $layers = (isset($cr['L']) && is_array($cr['L'])) ? array_slice($cr['L'], 0, 60) : [];
            foreach ($layers as $l) {
                if (!is_array($l) || !in_array($l['t'] ?? '', ['text', 'img', 'rect', 'ell'], true)) continue;
                $o = [
                    'id' => preg_replace('/[^a-z0-9]/', '', strtolower((string) ($l['id'] ?? ''))) ?: substr(md5(uniqid('', true)), 0, 8),
                    't'  => $l['t'],
                    'x'  => (int) ($l['x'] ?? 0), 'y' => (int) ($l['y'] ?? 0),
                    'w'  => (int) ($l['w'] ?? 100), 'h' => (int) ($l['h'] ?? 100),
                    'r'  => max(-180, min(180, (int) ($l['r'] ?? 0))),
                    'op' => max(0, min(100, (int) ($l['op'] ?? 100))),
                    'hd' => !empty($l['hd']) ? 1 : 0, 'lk' => !empty($l['lk']) ? 1 : 0,
                ];
                if ($l['t'] === 'text') {
                    $o += ['txt' => mb_substr((string) ($l['txt'] ?? ''), 0, 300), 'fs' => max(12, min(600, (int) ($l['fs'] ?? 90))), 'col' => $hex($l['col'] ?? '', '#ffffff'),
                           'al' => in_array($l['al'] ?? '', ['left', 'right', 'center'], true) ? $l['al'] : 'center', 'sh' => !empty($l['sh']) ? 1 : 0, 'mj' => !empty($l['mj']) ? 1 : 0,
                           'i' => !empty($l['i']) ? 1 : 0, 'u' => !empty($l['u']) ? 1 : 0, 's' => !empty($l['s']) ? 1 : 0, 'b' => (isset($l['b']) && (int) $l['b'] === 0) ? 0 : 1,
                           'ls' => max(0, min(40, (int) ($l['ls'] ?? 0))), 'st' => max(0, min(30, (int) ($l['st'] ?? 0))), 'sc' => $hex($l['sc'] ?? '', '#000000')];
                    $o['fn'] = (isset($l['fn']) && is_string($l['fn']) && preg_match('/^(g:[A-Za-z0-9 ]{1,40}|[a-z]{1,10})$/', $l['fn'])) ? $l['fn'] : '';
                } elseif ($l['t'] === 'img') {
                    $src = $l['src'] ?? '';
                    if (!is_string($src) || !(in_array($src, ['logo', 'adv'], true) || strpos($src, 'data:image/') === 0)) continue;
                    $o += ['src' => $src, 'm' => (($l['m'] ?? '') === 'contain') ? 'contain' : 'cover', 'zm' => max(0.5, min(4, (float) ($l['zm'] ?? 1))),
                           'px' => max(-100, min(100, (int) ($l['px'] ?? 0))), 'py' => max(-100, min(100, (int) ($l['py'] ?? 0))),
                           'circ' => !empty($l['circ']) ? 1 : 0, 'bgw' => !empty($l['bgw']) ? 1 : 0, 'bf' => (isset($l['bf']) && is_string($l['bf']) && preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9., ]{5,40}\))$/', $l['bf'])) ? $l['bf'] : '', 'ink' => (isset($l['ink']) && is_string($l['ink']) && preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9., ]{5,40}\))$/', $l['ink'])) ? $l['ink'] : '', 'rad' => max(0, min(1000, (int) ($l['rad'] ?? 0)))];
                } else {
                    $o += ['c1' => $hex($l['c1'] ?? '', '#000000'), 'c2' => $hex($l['c2'] ?? '', '#000000'), 'a1' => max(0, min(100, (int) ($l['a1'] ?? 100))),
                           'a2' => max(0, min(100, (int) ($l['a2'] ?? 100))), 'ang' => (int) ($l['ang'] ?? 0), 'rad' => max(0, min(1000, (int) ($l['rad'] ?? 0)))];
                }
                $c['L'][] = $o;
            }
            $crea[] = $c;
        }
    }
    return $crea;
    };
    $D['crea'] = $cleanCrea($in['D']['crea'] ?? null);
    $D['cmod'] = $cleanCrea($in['D']['cmod'] ?? null);
    $pubs = [];
    if (isset($in['D']['pubs']) && is_array($in['D']['pubs'])) {
        foreach (array_slice($in['D']['pubs'], 0, 100) as $p) {
            if (!is_array($p)) continue;
            $v = [];
            if (isset($p['v']) && is_array($p['v'])) {
                foreach (array_slice($p['v'], 0, 80, true) as $k => $val) {
                    if (!is_string($k) || !preg_match('/^[A-Za-z0-9_]{1,16}$/', $k) || !is_scalar($val)) continue;
                    $v[$k] = mb_substr((string) $val, 0, 20000);
                }
            }
            $pubs[] = [
                'id'   => preg_replace('/[^a-z0-9]/', '', strtolower((string) ($p['id'] ?? ''))) ?: substr(md5(uniqid('', true)), 0, 8),
                'n'    => mb_substr(wp_strip_all_tags((string) ($p['n'] ?? 'Publication')), 0, 80),
                'ts'   => (int) ($p['ts'] ?? 0),
                'type' => preg_replace('/[^a-z]/', '', strtolower((string) ($p['type'] ?? ''))),
                'fmt'  => in_array($p['fmt'] ?? '', ['post', 'story'], true) ? $p['fmt'] : 'post',
                'cap'  => mb_substr((string) ($p['cap'] ?? ''), 0, 2500),
                'th'   => (isset($p['th']) && is_string($p['th']) && strpos($p['th'], 'data:image/jpeg;base64,') === 0 && strlen($p['th']) < 80000) ? $p['th'] : '',
                'v'    => $v,
            ];
        }
    }
    $D['pubs'] = $pubs;
    $D['halls'] = [];
    if (isset($in['D']['halls']) && is_array($in['D']['halls'])) {
        foreach (array_slice($in['D']['halls'], 0, 20) as $h) {
            if (!is_array($h)) { continue; }
            $hn = is_scalar($h['n'] ?? null) ? mb_substr(wp_strip_all_tags((string) $h['n']), 0, 80) : '';
            $ha = is_scalar($h['a'] ?? null) ? mb_substr(wp_strip_all_tags((string) $h['a']), 0, 200) : '';
            if ($hn !== '' || $ha !== '') { $D['halls'][] = ['n' => $hn, 'a' => $ha]; }
        }
    }
    $pm = $in['D']['pmap'] ?? null;
    $D['pmap'] = ['on' => false];
    if (is_array($pm) && !empty($pm['on']) && isset($pm['m']) && is_array($pm['m'])) {
        $mm = [];
        foreach (['date', 'heure', 't1', 't2', 'adv', 'adr', 'cat', 'sc', 'jr', 'dom'] as $k) {
            if (isset($pm['m'][$k]) && is_numeric($pm['m'][$k])) { $mm[$k] = max(0, min(60, (int) $pm['m'][$k])); }
        }
        $D['pmap'] = ['on' => true, 'skip' => max(0, min(20, (int) ($pm['skip'] ?? 0))), 'm' => $mm];
    }
    $D['crc'] = (isset($in['D']['crc']) && is_string($in['D']['crc'])) ? preg_replace('/[^a-z0-9]/', '', strtolower($in['D']['crc'])) : '';
    $teams = [];
    if (isset($in['D']['teams']) && is_array($in['D']['teams'])) {
        $str = function ($v, $n) { return is_scalar($v) ? mb_substr((string) $v, 0, $n) : ''; };
        foreach (array_slice($in['D']['teams'], 0, 60) as $t) {
            if (!is_array($t)) continue;
            $teams[] = [
                'id' => preg_replace('/[^a-z0-9]/', '', strtolower($str($t['id'] ?? '', 16))),
                'n'  => $str($t['n'] ?? '', 80),
                'a'  => $str($t['a'] ?? '', 200),
                'g'  => $str($t['g'] ?? '', 80),
                'l'  => (isset($t['l']) && is_string($t['l']) && strpos($t['l'], 'data:image/') === 0) ? $t['l'] : '',
            ];
        }
    }
    $D['teams'] = $teams;
    $types = [];
    if (isset($in['D']['types']) && is_array($in['D']['types'])) {
        foreach ($in['D']['types'] as $t) {
            if (is_string($t) && in_array($t, ['match', 'result', 'compo', 'rank', 'mvp', 'ann', 'prog'], true) && !in_array($t, $types, true)) $types[] = $t;
        }
    }
    $D['types'] = $types ? $types : ['match', 'result', 'compo', 'rank', 'mvp', 'ann', 'prog'];
    $players = [];
    if (isset($in['D']['players']) && is_array($in['D']['players'])) {
        $s2 = function ($v, $n) { return is_scalar($v) ? mb_substr((string) $v, 0, $n) : ''; };
        foreach (array_slice($in['D']['players'], 0, 60) as $pl) {
            if (!is_array($pl)) continue;
            $ph = [];
            foreach (array_slice(is_array($pl['ph'] ?? null) ? $pl['ph'] : [], 0, 3) as $u) {
                if (is_string($u) && strpos($u, 'data:image/') === 0 && strlen($u) <= 400000) $ph[] = $u;
            }
            $players[] = ['id' => preg_replace('/[^a-z0-9]/', '', strtolower($s2($pl['id'] ?? '', 16))), 'n' => $s2($pl['n'] ?? '', 80),
                          'no' => $s2($pl['no'] ?? '', 4), 'p' => $s2($pl['p'] ?? '', 60), 'ph' => $ph,
                          'sq' => preg_replace('/[^a-z0-9]/', '', strtolower($s2($pl['sq'] ?? '', 16)))];
        }
    }
    $D['players'] = $players;
    $squads = [];
    if (isset($in['D']['squads']) && is_array($in['D']['squads'])) {
        $s3 = function ($v, $n) { return is_scalar($v) ? mb_substr((string) $v, 0, $n) : ''; };
        foreach (array_slice($in['D']['squads'], 0, 20) as $q) {
            if (!is_array($q)) continue;
            $squads[] = ['id' => preg_replace('/[^a-z0-9]/', '', strtolower($s3($q['id'] ?? '', 16))), 'n' => $s3($q['n'] ?? '', 60)];
        }
    }
    $D['squads'] = $squads;
    $D['onb'] = empty($in['D']['onb']) ? 0 : 1;
    $stl = [];
    if (isset($in['D']['stl']) && is_array($in['D']['stl'])) {
        foreach (['match', 'result', 'compo', 'rank', 'mvp', 'ann', 'prog'] as $t) {
            $v = $in['D']['stl'][$t] ?? '';
            if (is_string($v) && in_array($v, ['classique', 'moderne', 'sobre', 'bandeau', 'jourdematch', 'diagonale', 'date', 'scorefinal', 'compocarte', 'programme', 'matchsombre', 'resultatclair', 'resultatrayures', 'classementclair', 'classementsombre', 'mvpcarte', 'mvpclair', 'annoncecarte', 'annoncebleue', 'perso'], true)) $stl[$t] = $v;
        }
    }
    $D['stl'] = (object) $stl;
    $PL = [];
    if (isset($in['PL']) && is_array($in['PL'])) {
        foreach (array_slice($in['PL'], 0, 500) as $row) {
            if (!is_array($row)) continue;
            $PL[] = array_map(function ($c) {
                return mb_substr(is_scalar($c) ? (string) $c : '', 0, 300);
            }, array_slice(array_values($row), 0, 10));
        }
    }
    return ['D' => $D, 'PL' => $PL];
}

function cs_post(WP_REST_Request $req) {
    $x = cs_ctx($req);
    if (is_wp_error($x)) return $x;
    if ($x[1] !== 'admin') return new WP_Error('cs_ro', 'Lecture seule : code coach.', ['status' => 409]);
    $body = $req->get_json_params();
    $data = cs_clean_data(is_array($body) ? ($body['data'] ?? null) : null);
    if ($data === null) return new WP_Error('cs_bad', 'Données invalides.', ['status' => 400]);
    if (strlen(wp_json_encode($data)) > CS_MAX) return new WP_Error('cs_big', 'Données trop volumineuses (images à alléger).', ['status' => 413]);
    $opt = 'club_studio_d_' . $x[0];
    $old = get_option($opt, null);
    $rev = (is_array($old) ? (int) ($old['rev'] ?? 0) : 0) + 1;
    update_option($opt, ['rev' => $rev, 'data' => $data], false);
    return ['rev' => $rev];
}

/* ================= Stripe : appels API ================= */
function cs_stripe($method, $path, $params = []) {
    $sk = cs_set('sk');
    if ($sk === '') return new WP_Error('cs_nostripe', 'Paiement non configuré.', ['status' => 503]);
    $r = wp_remote_request('https://api.stripe.com/v1/' . $path, [
        'method' => $method, 'timeout' => 20, 'headers' => ['Authorization' => 'Bearer ' . $sk], 'body' => $params,
    ]);
    if (is_wp_error($r)) return new WP_Error('cs_net', 'Connexion à Stripe impossible.', ['status' => 502]);
    $code = (int) wp_remote_retrieve_response_code($r);
    $j = json_decode(wp_remote_retrieve_body($r), true);
    if ($code >= 300 || !is_array($j)) {
        $m = (is_array($j) && isset($j['error']['message'])) ? (string) $j['error']['message'] : 'Erreur Stripe.';
        return new WP_Error('cs_stripe', $m, ['status' => 502]);
    }
    return $j;
}

function cs_checkout(WP_REST_Request $req) {
    $x = cs_ctx($req, true);
    if (is_wp_error($x)) return $x;
    if ($x[1] !== 'admin') return new WP_Error('cs_ro', 'Réservé au dirigeant du club.', ['status' => 409]);
    if (!cs_stripe_ready()) return new WP_Error('cs_nostripe', 'Paiement non configuré.', ['status' => 503]);
    $b = $req->get_json_params();
    $plan = (is_array($b) && ($b['plan'] ?? '') === 'year') ? 'year' : 'month';
    $price = (string) cs_set('price_' . $plan);
    if ($price === '') return new WP_Error('cs_noprice', 'Formule indisponible.', ['status' => 503]);
    $c = cs_clubs()[$x[0]];
    $back = cs_app_url($x[0]);
    $p = [
        'mode' => 'subscription',
        'line_items' => [['price' => $price, 'quantity' => 1]],
        'client_reference_id' => $x[0],
        'success_url' => add_query_arg('abo', 'ok', $back),
        'cancel_url' => add_query_arg('abo', 'non', $back),
        'locale' => 'fr',
        'allow_promotion_codes' => 'true',
        'metadata' => ['club' => $x[0]],
        'subscription_data' => ['metadata' => ['club' => $x[0]]],
    ];
    // Si l'essai n'est pas terminé, le premier prélèvement n'a lieu qu'à sa fin.
    $exp = (string) ($c['exp'] ?? '');
    if ($exp !== '' && $exp > gmdate('Y-m-d', time() + DAY_IN_SECONDS) && empty($c['paid'])) {
        $p['subscription_data']['trial_end'] = strtotime($exp . ' 23:59:59 UTC');
    }
    if (!empty($c['cust'])) $p['customer'] = $c['cust'];
    elseif (!empty($c['email'])) $p['customer_email'] = $c['email'];
    $r = cs_stripe('POST', 'checkout/sessions', $p);
    if (is_wp_error($r)) return $r;
    return ['url' => (string) ($r['url'] ?? '')];
}

function cs_portal(WP_REST_Request $req) {
    $x = cs_ctx($req, true);
    if (is_wp_error($x)) return $x;
    if ($x[1] !== 'admin') return new WP_Error('cs_ro', 'Réservé au dirigeant du club.', ['status' => 409]);
    $c = cs_clubs()[$x[0]];
    if (empty($c['cust'])) return new WP_Error('cs_nocust', 'Aucun abonnement trouvé.', ['status' => 404]);
    $r = cs_stripe('POST', 'billing_portal/sessions', ['customer' => $c['cust'], 'return_url' => cs_app_url($x[0])]);
    if (is_wp_error($r)) return $r;
    return ['url' => (string) ($r['url'] ?? '')];
}

/* ================= Stripe : réception des événements ================= */
function cs_verify_sig($payload, $header, $secret, $now = null) {
    $t = '';
    $v = [];
    foreach (explode(',', (string) $header) as $part) {
        $kv = explode('=', trim($part), 2);
        if (count($kv) !== 2) continue;
        if ($kv[0] === 't') $t = $kv[1];
        elseif ($kv[0] === 'v1') $v[] = $kv[1];
    }
    if ($t === '' || !$v || !ctype_digit($t)) return false;
    $now = $now === null ? time() : $now;
    if (abs($now - (int) $t) > 300) return false;
    $exp = hash_hmac('sha256', $t . '.' . $payload, (string) $secret);
    foreach ($v as $s) if (hash_equals($exp, $s)) return true;
    return false;
}

function cs_webhook(WP_REST_Request $req) {
    $secret = (string) cs_set('whsec');
    if ($secret === '') return new WP_Error('cs_wh', 'Webhook non configuré.', ['status' => 503]);
    $payload = $req->get_body();
    if (!cs_verify_sig($payload, (string) $req->get_header('stripe_signature'), $secret)) {
        return new WP_Error('cs_sig', 'Signature invalide.', ['status' => 400]);
    }
    $ev = json_decode($payload, true);
    if (!is_array($ev) || empty($ev['id']) || empty($ev['type'])) return new WP_Error('cs_ev', 'Événement invalide.', ['status' => 400]);
    $k = 'cs_ev_' . md5((string) $ev['id']);
    if (get_transient($k)) return ['ok' => true, 'dup' => true];
    set_transient($k, 1, 2 * DAY_IN_SECONDS);
    cs_handle((string) $ev['type'], is_array($ev['data']['object'] ?? null) ? $ev['data']['object'] : []);
    return ['ok' => true];
}

function cs_handle($type, $o) {
    $all = cs_clubs();
    $cust = (isset($o['customer']) && is_string($o['customer'])) ? $o['customer'] : '';
    if ($type === 'checkout.session.completed') {
        $slug = sanitize_key((string) ($o['client_reference_id'] ?? ''));
        if (!isset($all[$slug]) || ($o['mode'] ?? '') !== 'subscription') return;
        $all[$slug]['cust'] = $cust;
        $all[$slug]['sub'] = is_string($o['subscription'] ?? null) ? $o['subscription'] : '';
        $all[$slug]['paid'] = true;
        cs_save($all);
        return;
    }
    $slug = '';
    foreach ($all as $s => $c) {
        if ($cust !== '' && ($c['cust'] ?? '') === $cust) { $slug = $s; break; }
    }
    if ($slug === '') {
        $m = $o['subscription_details']['metadata']['club'] ?? ($o['parent']['subscription_details']['metadata']['club'] ?? ($o['metadata']['club'] ?? ''));
        $slug = sanitize_key((string) $m);
    }
    if ($slug === '' && !empty($o['customer_email'])) {
        foreach ($all as $s => $c) {
            if (strcasecmp((string) ($c['email'] ?? ''), (string) $o['customer_email']) === 0) { $slug = $s; break; }
        }
    }
    if ($slug === '' || !isset($all[$slug])) return;
    if ($type === 'invoice.paid') {
        $end = 0;
        foreach (($o['lines']['data'] ?? []) as $l) {
            $e = (int) ($l['period']['end'] ?? 0);
            if ($e > $end) $end = $e;
        }
        if ($end <= 0) return;
        $new = gmdate('Y-m-d', $end + (int) cs_set('grace') * DAY_IN_SECONDS);
        if ((string) ($all[$slug]['exp'] ?? '') < $new) $all[$slug]['exp'] = $new;
        $all[$slug]['paid'] = true;
        if ($cust !== '') $all[$slug]['cust'] = $cust;
        cs_save($all);
        $amt = (int) ($o['amount_paid'] ?? 0);
        if ($amt > 0) {
            cs_pay_add($slug, $amt, (string) ($o['currency'] ?? 'eur'), 'paye', 'stripe', '', (int) ($o['status_transitions']['paid_at'] ?? time()),
                       gmdate('Y-m-d', $end), (string) ($o['hosted_invoice_url'] ?? ''), '', 'inv_' . (string) ($o['id'] ?? uniqid()));
        }
    } elseif ($type === 'invoice.payment_failed') {
        cs_pay_add($slug, (int) ($o['amount_due'] ?? 0), (string) ($o['currency'] ?? 'eur'), 'echec', 'stripe', '', time(), '',
                   (string) ($o['hosted_invoice_url'] ?? ''), 'Paiement refusé', 'fail_' . (string) ($o['id'] ?? uniqid()));
        $c = $all[$slug];
        if (!empty($c['email'])) {
            cs_mail($c['email'], 'Le paiement de votre abonnement Clubify a échoué',
                "Bonjour,\n\nLe dernier paiement de votre abonnement n'a pas abouti. Pour mettre à jour votre moyen de paiement, ouvrez l'application, onglet « Réglages », puis « Gérer mon abonnement » :\n" . cs_app_url($slug) . "\n\nClubify");
        }
        cs_mail(get_option('admin_email'), 'Paiement échoué : ' . $c['name'], 'Le paiement de ' . $c['name'] . " a échoué.");
    } elseif ($type === 'customer.subscription.deleted') {
        $all[$slug]['paid'] = false;
        $today = gmdate('Y-m-d');
        if ((string) ($all[$slug]['exp'] ?? '') > $today) $all[$slug]['exp'] = $today;
        cs_save($all);
        if (!empty($all[$slug]['email'])) {
            cs_mail($all[$slug]['email'], 'Votre abonnement Clubify est terminé',
                "Bonjour,\n\nVotre abonnement Clubify est terminé. Pour reprendre, ouvrez l'application et choisissez « S'abonner » dans l'onglet « Mon club » :\n" . cs_app_url($slug) . "\n\nClubify");
        }
    }
}

/* ================= Inscription à l'essai gratuit ================= */
add_action('admin_post_nopriv_clubify_signup', 'cs_signup');
add_action('admin_post_clubify_signup', 'cs_signup');
function cs_signup() {
    $back = home_url('/?clubify=inscription');
    if (!empty($_POST['site'])) { wp_safe_redirect($back); exit; } // champ piège pour les robots
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $k = 'cs_su_' . md5($ip);
    $n = (int) get_transient($k);
    if ($n >= 5) wp_die('Trop de demandes, réessayez plus tard.', 'Clubify', ['response' => 429]);
    $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
    $email = sanitize_email(wp_unslash($_POST['email'] ?? ''));
    if ($name === '' || !is_email($email) || empty($_POST['cgu'])) { wp_safe_redirect(add_query_arg('err', 1, $back)); exit; }
    $all = cs_clubs();
    foreach ($all as $c) {
        if (strcasecmp((string) ($c['email'] ?? ''), $email) === 0) { wp_safe_redirect(add_query_arg('err', 2, $back)); exit; }
    }
    $slug = sanitize_title($name);
    if ($slug === '') $slug = 'club';
    $base = $slug;
    $i = 2;
    while (isset($all[$slug])) { $slug = $base . '-' . $i++; }
    $all[$slug] = cs_new_club($name, $email, gmdate('Y-m-d', time() + (int) cs_set('trial') * DAY_IN_SECONDS));
    cs_save($all);
    set_transient($k, $n + 1, HOUR_IN_SECONDS);
    cs_welcome($slug, $all[$slug]);
    cs_mail(get_option('admin_email'), 'Nouvel essai Clubify : ' . $name, $name . ' <' . $email . ">\n" . cs_app_url($slug));
    wp_safe_redirect(add_query_arg('ok', 1, $back));
    exit;
}

function cs_signup_page() {
    $msg = '';
    if (isset($_GET['ok'])) $msg = '<p class="ok">Merci ! Votre essai commence : le lien et les codes viennent d\'être envoyés par e-mail (pensez à vérifier les courriers indésirables).</p>';
    elseif (isset($_GET['err'])) $msg = '<p class="ko">' . ((string) $_GET['err'] === '2' ? 'Un essai a déjà été créé avec cet e-mail.' : 'Indiquez le nom du club, un e-mail valide et acceptez les conditions.') . '</p>';
    $cgu = (string) cs_set('cgu');
    $cg = $cgu !== '' ? '<a href="' . esc_url($cgu) . '" target="_blank" rel="noopener">conditions d\'utilisation</a>' : 'conditions d\'utilisation';
    $d = (int) cs_set('trial');
    return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Clubify – Essai gratuit</title><style>'
      . 'body{margin:0;font:16px/1.5 system-ui,Arial,sans-serif;background:#eef1f6;color:#0f1b33}header{background:#0f1b33;color:#fff;padding:18px 20px}header b{font:800 26px Arial Narrow,Arial,sans-serif;letter-spacing:.03em}header b span{color:#ff6a00}header i{display:block;color:#c9d3e8;font-size:14px}'
      . 'main{max-width:460px;margin:22px auto;padding:0 16px}.card{background:#fff;border:1px solid #d6dceb;border-radius:14px;padding:20px}h1{font:800 26px/1.15 Arial Narrow,Arial,sans-serif;text-transform:uppercase;margin:0 0 6px}label{display:block;margin-top:14px;font-size:14px;color:#5b6b88}input[type=text],input[type=email]{width:100%;box-sizing:border-box;margin-top:4px;padding:12px;border:1px solid #d6dceb;border-radius:8px;font:16px system-ui}'
      . 'button{margin-top:18px;width:100%;padding:14px;border:0;border-radius:10px;background:#0f1b33;color:#fff;font:700 16px system-ui;cursor:pointer}.chk{display:flex;gap:8px;align-items:flex-start;font-size:14px;color:#0f1b33}.ok{background:#e7f7ec;padding:12px;border-radius:8px}.ko{background:#fdeaea;padding:12px;border-radius:8px}.h{position:absolute;left:-9999px}'
      . '</style></head><body><header><b>CLUB<span>IFY</span></b><i>Moins de com’, plus de sport</i></header><main><div class="card"><h1>Essai gratuit ' . $d . ' jours</h1><p>Sans carte bancaire. Vous recevez le lien et les codes par e-mail.</p>' . $msg
      . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="clubify_signup">'
      . '<label>Nom du club<input type="text" name="name" required maxlength="80"></label><label>E-mail du responsable<input type="email" name="email" required maxlength="120"></label>'
      . '<div class="h"><label>Site<input type="text" name="site" tabindex="-1" autocomplete="off"></label></div>'
      . '<label class="chk"><input type="checkbox" name="cgu" value="1" required> <span>J\'accepte les ' . $cg . '.</span></label>'
      . '<button type="submit">Démarrer mon essai gratuit</button></form></div></main></body></html>';
}


/* ================= Base de données : règlements ================= */
function cs_tbl() { global $wpdb; return $wpdb->prefix . 'clubify_payments'; }
function cs_db() {
    global $wpdb;
    if ((int) get_option('clubify_db', 0) >= 1) return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = cs_tbl();
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  club varchar(80) NOT NULL DEFAULT '',
  ref varchar(120) NOT NULL DEFAULT '',
  amount_cents int(11) NOT NULL DEFAULT 0,
  currency varchar(8) NOT NULL DEFAULT 'eur',
  status varchar(20) NOT NULL DEFAULT 'paye',
  source varchar(20) NOT NULL DEFAULT 'stripe',
  method varchar(30) NOT NULL DEFAULT '',
  paid_at datetime NOT NULL,
  period_end date DEFAULT NULL,
  url varchar(255) NOT NULL DEFAULT '',
  note varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY ref (ref),
  KEY club (club)
) $c;");
    update_option('clubify_db', 1);
}
function cs_pay_add($club, $cents, $cur, $status, $source, $method, $ts, $period, $url, $note, $ref) {
    global $wpdb;
    cs_db();
    $t = cs_tbl();
    $row = ['club' => $club, 'ref' => $ref, 'amount_cents' => (int) $cents, 'currency' => strtolower((string) $cur), 'status' => $status,
            'source' => $source, 'method' => $method, 'paid_at' => gmdate('Y-m-d H:i:s', (int) $ts),
            'period_end' => $period !== '' ? $period : null, 'url' => mb_substr((string) $url, 0, 255), 'note' => mb_substr((string) $note, 0, 255)];
    $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE ref = %s", $ref));
    if ($id) { $wpdb->update($t, $row, ['id' => (int) $id]); return (int) $id; }
    $wpdb->insert($t, $row);
    return (int) $wpdb->insert_id;
}
function cs_pay_list($limit = 500) {
    global $wpdb;
    cs_db();
    $t = cs_tbl();
    $r = $wpdb->get_results($wpdb->prepare("SELECT * FROM $t ORDER BY paid_at DESC, id DESC LIMIT %d", (int) $limit), ARRAY_A);
    return is_array($r) ? $r : [];
}
function cs_pay_delete($id) { global $wpdb; cs_db(); $wpdb->delete(cs_tbl(), ['id' => (int) $id]); }
function cs_pay_manual($club, $euros, $method, $months, $date, $note) {
    $all = cs_clubs();
    if (!isset($all[$club]) || $euros <= 0) return false;
    $method = in_array($method, ['virement', 'cheque', 'especes', 'autre'], true) ? $method : 'autre';
    $months = max(0, min(36, (int) $months));
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) ? $date : gmdate('Y-m-d');
    $period = '';
    if ($months > 0) {
        $base = max(gmdate('Y-m-d'), (string) ($all[$club]['exp'] ?? ''));
        $period = gmdate('Y-m-d', strtotime($base . ' +' . $months . ' months'));
        $all[$club]['exp'] = $period;
        $all[$club]['paid'] = true;
        cs_save($all);
    }
    cs_pay_add($club, (int) round($euros * 100), 'eur', 'paye', 'manuel', $method, strtotime($date . ' 12:00:00 UTC'), $period, '', $note, 'man_' . uniqid('', true));
    return true;
}
function cs_euro($cents, $cur = 'eur') { return number_format(((int) $cents) / 100, 2, ',', ' ') . ' ' . (strtolower($cur) === 'eur' ? '€' : strtoupper($cur)); }
function cs_stats() {
    $t = gmdate('Y-m-d');
    $s = ['essai' => 0, 'abonne' => 0, 'expire' => 0, 'mois' => 0, 'annee' => 0, 'echecs' => 0];
    foreach (cs_clubs() as $c) {
        $e = (string) ($c['exp'] ?? '');
        if ($e !== '' && $e < $t) $s['expire']++;
        elseif (!empty($c['paid'])) $s['abonne']++;
        else $s['essai']++;
    }
    $m = gmdate('Y-m');
    $y = gmdate('Y');
    foreach (cs_pay_list(2000) as $p) {
        if ($p['status'] === 'paye') {
            if (substr($p['paid_at'], 0, 7) === $m) $s['mois'] += (int) $p['amount_cents'];
            if (substr($p['paid_at'], 0, 4) === $y) $s['annee'] += (int) $p['amount_cents'];
        } elseif ($p['status'] === 'echec' && substr($p['paid_at'], 0, 7) === $m) {
            $s['echecs']++;
        }
    }
    return $s;
}
function cs_csv() {
    $o = "\xEF\xBB\xBFDate;Club;Montant;Devise;Statut;Source;Mode;Référence;Fin de période;Note\n";
    $all = cs_clubs();
    foreach (cs_pay_list(5000) as $p) {
        $n = isset($all[$p['club']]['name']) ? $all[$p['club']]['name'] : $p['club'];
        $row = [substr($p['paid_at'], 0, 10), $n, number_format(((int) $p['amount_cents']) / 100, 2, ',', ''), strtoupper($p['currency']), $p['status'], $p['source'], $p['method'], $p['ref'], (string) $p['period_end'], $p['note']];
        $o .= implode(';', array_map(function ($v) {
            $v = (string) $v;
            if ($v !== '' && strpos('=+-@', $v[0]) !== false) $v = "'" . $v;
            return '"' . str_replace('"', '""', $v) . '"';
        }, $row)) . "\n";
    }
    return $o;
}
add_action('admin_post_clubify_export', 'cs_export');
function cs_export() {
    if (!current_user_can('manage_options') || !wp_verify_nonce((string) ($_GET['_wpnonce'] ?? ''), 'clubify_export')) wp_die('Accès refusé.', 'Clubify', ['response' => 403]);
    nocache_headers();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="clubify-reglements-' . gmdate('Y-m-d') . '.csv"');
    echo cs_csv();
    exit;
}
function cs_admin_pay() {
    if (!current_user_can('manage_options')) return;
    $msg = '';
    if (isset($_POST['cs_pay']) && check_admin_referer('cs_pay')) {
        $ok = cs_pay_manual(sanitize_key($_POST['club'] ?? ''), (float) str_replace(',', '.', (string) ($_POST['euros'] ?? '0')), sanitize_key($_POST['method'] ?? ''),
                            (int) ($_POST['months'] ?? 0), sanitize_text_field(wp_unslash($_POST['date'] ?? '')), sanitize_text_field(wp_unslash($_POST['note'] ?? '')));
        $msg = $ok ? '<div class="notice notice-success"><p>Règlement enregistré.</p></div>' : '<div class="notice notice-error"><p>Club ou montant invalide.</p></div>';
    }
    if (isset($_POST['cs_paydel']) && check_admin_referer('cs_paydel')) {
        cs_pay_delete((int) ($_POST['id'] ?? 0));
        $msg = '<div class="notice notice-success"><p>Règlement supprimé.</p></div>';
    }
    $all = cs_clubs();
    $S = cs_stats();
    $lab = ['paye' => 'Payé', 'echec' => 'Échec', 'rembourse' => 'Remboursé'];
    echo '<div class="wrap"><h1>Clubify – Règlements</h1>' . $msg;
    echo '<p><strong>' . (int) $S['essai'] . '</strong> essais en cours · <strong>' . (int) $S['abonne'] . '</strong> abonnés · <strong>' . (int) $S['expire'] . '</strong> expirés'
       . ' &nbsp;|&nbsp; Encaissé ce mois : <strong>' . esc_html(cs_euro($S['mois'])) . '</strong> · cette année : <strong>' . esc_html(cs_euro($S['annee'])) . '</strong>'
       . ($S['echecs'] ? ' · <span style="color:#b32d2e">' . (int) $S['echecs'] . ' paiement(s) échoué(s) ce mois</span>' : '') . '</p>';
    echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=clubify_export'), 'clubify_export')) . '">Exporter en CSV (Excel)</a></p>';
    echo '<h2>Enregistrer un règlement manuel</h2><form method="post">';
    wp_nonce_field('cs_pay');
    echo '<p><select name="club" required><option value="">Club…</option>';
    foreach ($all as $slug => $c) echo '<option value="' . esc_attr($slug) . '">' . esc_html($c['name']) . '</option>';
    echo '</select> <input name="euros" placeholder="Montant en €" size="10" required> '
       . '<select name="method"><option value="virement">Virement</option><option value="cheque">Chèque</option><option value="especes">Espèces</option><option value="autre">Autre</option></select> '
       . '<input type="date" name="date"> <input name="months" type="number" min="0" max="36" placeholder="Mois offerts" title="Prolonge l\'accès de ce nombre de mois" style="width:110px"> '
       . '<input name="note" placeholder="Note" size="24"> <button class="button button-primary" name="cs_pay" value="1">Enregistrer</button></p></form>';
    echo '<h2>Historique</h2><table class="widefat striped"><thead><tr><th>Date</th><th>Club</th><th>Montant</th><th>Statut</th><th>Source</th><th>Fin de période</th><th></th></tr></thead><tbody>';
    $rows = cs_pay_list(300);
    if (!$rows) echo '<tr><td colspan="7">Aucun règlement pour l\'instant.</td></tr>';
    foreach ($rows as $p) {
        $n = isset($all[$p['club']]['name']) ? $all[$p['club']]['name'] : $p['club'];
        $st = $lab[$p['status']] ?? $p['status'];
        $src = $p['source'] === 'stripe' ? 'Stripe' : 'Manuel (' . $p['method'] . ')';
        echo '<tr><td>' . esc_html(cs_fdate(substr($p['paid_at'], 0, 10))) . '</td><td>' . esc_html($n) . '</td><td>' . esc_html(cs_euro($p['amount_cents'], $p['currency'])) . '</td>'
           . '<td' . ($p['status'] === 'echec' ? ' style="color:#b32d2e"' : '') . '>' . esc_html($st) . '</td><td>'
           . ($p['url'] !== '' ? '<a href="' . esc_url($p['url']) . '" target="_blank" rel="noopener">' . esc_html($src) . '</a>' : esc_html($src)) . '</td>'
           . '<td>' . esc_html(cs_fdate((string) $p['period_end'])) . '</td><td><form method="post" onsubmit="return confirm(\'Supprimer cette ligne ?\')" style="display:inline">';
        wp_nonce_field('cs_paydel');
        echo '<input type="hidden" name="id" value="' . (int) $p['id'] . '"><button class="button-link" name="cs_paydel" value="1">Supprimer</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
}

/* ================= Connexion et codes oubliés ================= */
function cs_find_club($id) {
    $all = cs_clubs();
    $k = sanitize_key((string) $id);
    if ($k !== '' && isset($all[$k])) return [$k, $all[$k]];
    $e = strtolower(trim((string) $id));
    if ($e !== '' && is_email($e)) {
        foreach ($all as $s => $c) {
            if (strtolower((string) ($c['email'] ?? '')) === $e) return [$s, $c];
        }
    }
    return null;
}
function cs_login(WP_REST_Request $req) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $key = 'cs_fail_' . md5($ip);
    $fails = (int) get_transient($key);
    if ($fails >= 20) return new WP_Error('cs_locked', 'Trop d\'essais, réessayez dans 10 minutes.', ['status' => 429]);
    $b = $req->get_json_params();
    $id = is_array($b) ? (string) ($b['id'] ?? '') : '';
    $code = is_array($b) ? (string) ($b['code'] ?? '') : '';
    $f = $code !== '' ? cs_find_club($id) : null;
    $role = '';
    if ($f) {
        $adm = (string) ($f[1]['admin'] ?? '');
        $vw = (string) ($f[1]['view'] ?? '');
        if ($adm !== '' && hash_equals($adm, $code)) $role = 'admin';
        elseif ($vw !== '' && hash_equals($vw, $code)) $role = 'view';
    }
    if ($role === '') {
        set_transient($key, $fails + 1, 600);
        return new WP_Error('cs_login', 'Identifiant ou code incorrect.', ['status' => 403]);
    }
    return ['url' => cs_app_url($f[0]), 'role' => $role];
}
function cs_recover(WP_REST_Request $req) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $k = 'cs_rc_' . md5($ip);
    $n = (int) get_transient($k);
    if ($n >= 5) return new WP_Error('cs_locked', 'Trop de demandes, réessayez plus tard.', ['status' => 429]);
    set_transient($k, $n + 1, HOUR_IN_SECONDS);
    $b = $req->get_json_params();
    $e = strtolower(trim(is_array($b) ? (string) ($b['email'] ?? '') : ''));
    if (is_email($e)) {
        foreach (cs_clubs() as $s => $c) {
            if (strtolower((string) ($c['email'] ?? '')) === $e) {
                cs_mail($e, 'Vos codes Clubify', "Bonjour,\n\nVoici vos accès Clubify.\n\nClub : " . $c['name'] . "\nLien : " . cs_app_url($s)
                    . "\nCode dirigeant : " . ($c['admin'] ?? '') . "\nCode coach : " . ($c['view'] ?? '') . "\n\nClubify");
                break;
            }
        }
    }
    return ['ok' => true]; // même réponse, que l'adresse existe ou non
}

/* ================= Pages : accueil et connexion ================= */
function cs_logo_svg() {
    return <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 224.6 64" role="img" aria-label="Clubify, Moins de com’, plus de sport"><g><rect width="64" height="64" rx="14" fill="#fff"/><circle cx="32" cy="32" r="15" fill="none" stroke="#0F1B33" stroke-width="3.5"/><path d="M32 9v46" stroke="#0F1B33" stroke-width="3.5" stroke-linecap="round"/><circle cx="32" cy="32" r="5" fill="#FF6A00"/></g><path transform="translate(82.00 40) scale(0.03400 -0.03400)" d="M55 115V585L170 700H512L625 587V480H489V537L442 584H242L191 533V167L242 116H442L489 163V220H625V113L512 0H170Z" fill="#fff"/><path transform="translate(104.87 40) scale(0.03400 -0.03400)" d="M65 700H201V115H551V0H65Z" fill="#fff"/><path transform="translate(124.54 40) scale(0.03400 -0.03400)" d="M65 120V700H201V167L252 116H448L499 167V700H635V120L515 0H185Z" fill="#fff"/><path transform="translate(148.94 40) scale(0.03400 -0.03400)" d="M65 700H504L604 600V404L564 363L635 291V108L527 0H65ZM434 407 470 443V551L435 586H198V407ZM458 114 501 157V255L458 298H198V114Z" fill="#fff"/><path transform="translate(172.32 40) scale(0.03400 -0.03400)" d="M70 700H206V0H70Z" fill="#FF6A00"/><path transform="translate(182.31 40) scale(0.03400 -0.03400)" d="M65 700H561V585H201V391H513V276H201V0H65Z" fill="#FF6A00"/><path transform="translate(202.49 40) scale(0.03400 -0.03400)" d="M249 286 0 700H149L316 413H318L485 700H634L385 286V0H249Z" fill="#FF6A00"/></svg>
SVG;
}
function cs_css() {
    return <<<'CSS'
:root{--n:#0F1B33;--o:#FF6A00;--b:#EEF1F6;--s:#5B6B88;--l:#D6DCEA}*{box-sizing:border-box}html{scroll-behavior:smooth}
body{margin:0;font:17px/1.55 Inter,system-ui,Arial,sans-serif;color:var(--n);background:#fff}.w{max-width:1080px;margin:auto;padding:0 20px}
h1,h2,h3,.tt{font-family:'Chakra Petch','Arial Narrow',Arial,sans-serif;font-weight:700;text-transform:uppercase;letter-spacing:.01em;line-height:1.02;margin:0}
header.top{position:sticky;top:0;z-index:20;background:var(--n);color:#fff}header.top .w{display:flex;align-items:center;justify-content:space-between;gap:12px;height:62px}
header.top svg{height:34px;width:auto;display:block}nav.m{display:none;gap:22px;font-weight:500;font-size:15px}nav.m a{color:#c9d3e8;text-decoration:none}
.btn{display:inline-block;padding:12px 20px;border-radius:10px;font:600 16px Inter,Arial;text-decoration:none;border:2px solid transparent;cursor:pointer}
.b1{background:var(--o);color:var(--n)}.b2{background:transparent;color:#fff;border-color:#fff}.b3{background:var(--n);color:#fff}header.top .btn{padding:9px 16px;font-size:15px}
.hero{background:var(--n);color:#fff;padding:54px 0 64px}.hero .w{display:grid;gap:36px}.hero h1{font-size:clamp(44px,9vw,80px);font-weight:800}
.hero p{color:#c9d3e8;font-size:19px;max-width:560px}.hero em{color:#9FB0CF}.cta{display:flex;gap:12px;flex-wrap:wrap;margin:22px 0 8px}
.mock{background:#14274a;border:1px solid #2a3d66;border-radius:10px;padding:22px;text-align:center;max-width:300px;margin:auto}.mock small{color:#9FB0CF;letter-spacing:.14em}
.mock b{display:block;font:700 50px/1 'Chakra Petch',Arial;color:#fff;text-transform:uppercase}.mock i{display:block;width:70px;height:5px;background:var(--o);margin:8px auto 16px}
.vs{display:flex;justify-content:center;align-items:center;gap:12px}.vs span{width:70px;height:70px;border-radius:50%;background:#fff}.vs em{font:700 28px 'Chakra Petch',Arial;color:var(--o);font-style:normal}
.nm{display:flex;justify-content:space-around;margin-top:10px;font-size:14px;font-weight:600}.dt{margin-top:16px;background:rgba(255,255,255,.08);padding:10px;font-weight:700}
section.s{padding:60px 0}.s h2{font-size:clamp(34px,6vw,50px);font-weight:800;margin-bottom:26px}.alt{background:var(--b)}
.g{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(230px,1fr))}.f{background:var(--b);border-radius:12px;padding:20px}.alt .f{background:#fff}
.f h3{font-size:25px;font-weight:800;margin-bottom:6px}.f p{margin:0;color:var(--s);font-size:16px}
.st{display:grid;gap:18px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr))}.st div{border-top:6px solid var(--n);padding-top:12px}.st b{font:700 38px 'Chakra Petch',Arial}.st p{margin:2px 0 0;color:var(--s)}
.pr{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(250px,1fr))}.p{border-radius:12px;padding:24px;background:#fff;border:1px solid var(--l)}.p.h{background:var(--n);color:#fff;border-top:8px solid var(--o)}
.p .pp{font:700 54px/1.1 'Chakra Petch',Arial}.p ul{padding-left:18px;margin:10px 0 18px;font-size:16px}.p .k{font-weight:700;letter-spacing:.1em;text-transform:uppercase;font-size:14px;color:var(--s)}.p.h .k{color:#9FB0CF}
details{border-bottom:1px solid var(--l);padding:14px 0}summary{cursor:pointer;font-weight:600}details p{color:var(--s);margin:8px 0 0}
.note{background:var(--b);border-radius:12px;padding:20px 24px}footer{background:var(--n);color:#c9d3e8;padding:30px 0;font-size:15px}footer a{color:#fff}
.box{max-width:430px;margin:30px auto;padding:0 16px}.card{background:#fff;border:1px solid var(--l);border-radius:14px;padding:24px}.card h1{font-size:34px;font-weight:800;margin-bottom:6px}
label{display:block;margin-top:14px;font-size:14px;color:var(--s)}input[type=text],input[type=email],input[type=password]{width:100%;margin-top:4px;padding:12px;border:1px solid var(--l);border-radius:8px;font:16px system-ui}
.full{width:100%;margin-top:18px}.msg{min-height:22px;color:#b32d2e;font-size:15px;margin-top:10px}.lk{display:block;margin-top:14px;color:var(--n);font-size:15px}
@media(min-width:860px){nav.m{display:flex}.hero .w{grid-template-columns:1.2fr .8fr;align-items:center}}
CSS;
}
function cs_page_head($title, $extra = '') {
    return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#0F1B33">'
         . '<title>' . esc_html($title) . '</title><link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=Chakra+Petch:wght@600;700&family=Inter:wght@400;500;600&display=swap" rel="stylesheet">'
         . $extra . '<style>' . cs_css() . '</style></head><body>';
}
function cs_top($right) {
    return '<header class="top"><div class="w"><a href="' . esc_url(home_url('/?clubify=accueil')) . '" aria-label="Clubify">' . cs_logo_svg() . '</a>' . $right . '</div></header>';
}

function cs_landing() {
    $tr = (int) cs_set('trial');
    $pm = esc_html((string) cs_set('label_month'));
    $py = esc_html((string) cs_set('label_year'));
    $lg = esc_url(home_url('/?clubify=connexion'));
    $su = esc_url(home_url('/?clubify=inscription'));
    $cgu = (string) cs_set('cgu');
    $ct = (string) cs_set('contact');
    $nav = '<nav class="m"><a href="#fonctions">Fonctions</a><a href="#etapes">Comment ça marche</a><a href="#tarifs">Tarifs</a><a href="#faq">Questions</a></nav><a class="btn b2" href="' . $lg . '">Se connecter</a>';
    $h = cs_page_head('Clubify – Moins de com’, plus de sport') . cs_top($nav);
    $h .= '<section class="hero"><div class="w"><div><p style="margin:0 0 10px;font-weight:600;letter-spacing:.12em;text-transform:uppercase;font-size:14px">Hand · foot · basket · rugby · volley</p>'
        . '<h1>Vos visuels de match,<br>prêts en 30 secondes.</h1><p>Match day, résultat, composition, classement : créez les visuels Instagram de votre club depuis un téléphone, aux couleurs de votre club.<br><em>Moins de com’, plus de sport.</em></p>'
        . '<div class="cta"><a class="btn b1" href="' . $su . '">Essai gratuit ' . $tr . ' jours</a><a class="btn b2" href="' . $lg . '">Se connecter</a></div><small style="color:#9FB0CF">Sans carte bancaire. Sans engagement.</small></div>'
        . '<div class="mock" aria-hidden="true"><small>VOTRE CLUB</small><b>Match day</b><i></i><div class="vs"><span></span><em>VS</em><span></span></div><div class="nm"><span>Votre club</span><span>Adversaire</span></div><div class="dt">SAM. 15 NOV • 20H30<br><small>Halle des sports</small></div></div></div></section>';
    $feat = [
        ['6 types de visuels', 'Match day, résultat, composition, classement, joueur du match et annonce libre.'],
        ['Publication et story', 'Le bon format pour Instagram : publication 4:5 ou story 9:16, en un geste.'],
        ['Composition sur le terrain', 'Vos joueurs placés sur le terrain de votre sport, remplaçants compris.'],
        ['Planning de la ligue', 'Importez le fichier une fois : journées, dates, heures et adresses sont prêtes.'],
        ['Votre poule en mémoire', 'Adversaires, adresses et logos enregistrés : il suffit de les choisir.'],
        ['Vos visuels existants', 'Gardez votre design : importez-le comme fond et ne changez que les informations.'],
        ['Partagé entre téléphones', 'Dirigeants et coachs voient les mêmes réglages. Un code dirigeant, un code coach.'],
        ['Légende prête à copier', 'Emojis et hashtags générés pour chaque visuel, à publier tels quels.'],
    ];
    $h .= '<section class="s" id="fonctions"><div class="w"><h2>Tout pour la com’ du week-end</h2><div class="g">';
    foreach ($feat as $f) $h .= '<div class="f"><h3>' . $f[0] . '</h3><p>' . $f[1] . '</p></div>';
    $h .= '</div></div></section>';
    $h .= '<section class="s alt" id="etapes"><div class="w"><h2>Comment ça marche</h2><div class="st">'
        . '<div><b>1</b><p><strong>Vous créez votre club</strong><br>Logo, couleurs, police : réglés une seule fois.</p></div>'
        . '<div><b>2</b><p><strong>Vous importez le planning</strong><br>Le fichier de la ligue, et votre poule est prête.</p></div>'
        . '<div><b>3</b><p><strong>Chaque semaine, quelques touches</strong><br>Le visuel et sa légende sont prêts à publier.</p></div></div></div></section>';
    $h .= '<section class="s" id="tarifs"><div class="w"><h2>Des tarifs simples</h2><div class="pr">'
        . '<div class="p"><div class="k">Essai</div><div class="pp">0 €</div><ul><li>' . $tr . ' jours</li><li>Toutes les fonctions</li><li>Sans carte bancaire</li></ul><a class="btn b3" href="' . $su . '">Démarrer l’essai</a></div>'
        . '<div class="p h"><div class="k">Club mensuel</div><div class="pp">' . $pm . '</div><ul><li>Visuels illimités</li><li>Partage entre téléphones</li><li>Mises à jour et assistance</li><li>Résiliable à tout moment</li></ul><a class="btn b1" href="' . $su . '">Essayer gratuitement</a></div>'
        . '<div class="p"><div class="k">Club annuel</div><div class="pp">' . $py . '</div><ul><li>Tout ce que contient la formule mensuelle</li><li>Un seul paiement par an</li><li>Carte bancaire ou prélèvement SEPA</li></ul><a class="btn b3" href="' . $su . '">Essayer gratuitement</a></div></div></div></section>';
    $h .= '<section class="s alt"><div class="w"><div class="note"><h2 style="font-size:34px;margin-bottom:8px">Vos données restent protégées</h2>'
        . '<p style="margin:0">Les compositions, noms et photos de joueurs restent sur le téléphone. Seuls l’identité du club et le planning sont partagés, avec un code d’accès propre à votre club. Les paiements sont traités par Stripe : nous ne voyons jamais vos numéros de carte.</p></div></div></section>';
    $faq = [
        ['Faut-il installer quelque chose ?', 'Non. Clubify s’ouvre dans le navigateur du téléphone ou de l’ordinateur, et peut être ajouté à l’écran d’accueil.'],
        ['Comment mes coachs se connectent-ils ?', 'Avec le code coach de votre club : ils créent leurs visuels sans pouvoir modifier les réglages du club.'],
        ['Puis-je garder mes propres visuels ?', 'Oui. Importez votre visuel de match day ou de résultat comme fond, puis placez seulement les informations qui changent.'],
        ['Quels sports sont gérés ?', 'Handball, football, basket, rugby et volley ont leur terrain pour les compositions. Les autres sports fonctionnent avec une liste de joueurs.'],
        ['Peut-on publier directement sur Instagram ?', 'Le bouton Partager envoie le visuel et sa légende vers Instagram depuis le téléphone. La programmation automatique n’est pas incluse.'],
        ['Comment payer et résilier ?', 'Par carte ou prélèvement SEPA, sur une page de paiement sécurisée. Vous gérez ou résiliez votre abonnement vous-même, à tout moment.'],
        ['J’ai perdu mon code.', 'Sur la page de connexion, « Code oublié » vous renvoie vos codes par e-mail.'],
    ];
    $h .= '<section class="s" id="faq"><div class="w"><h2>Questions fréquentes</h2>';
    foreach ($faq as $q) $h .= '<details><summary>' . $q[0] . '</summary><p>' . $q[1] . '</p></details>';
    $h .= '</div></section><section class="hero" style="padding:46px 0"><div class="w" style="text-align:center;grid-template-columns:1fr"><h1 style="font-size:clamp(36px,7vw,56px)">Testez avec le logo de votre club</h1><div class="cta" style="justify-content:center"><a class="btn b1" href="' . $su . '">Essai gratuit ' . $tr . ' jours</a><a class="btn b2" href="' . $lg . '">Se connecter</a></div></div></section>';
    $h .= '<footer><div class="w">© Clubify – Moins de com’, plus de sport.'
        . ($cgu !== '' ? ' · <a href="' . esc_url($cgu) . '">Conditions d’utilisation</a>' : '')
        . ($ct !== '' ? ' · <a href="mailto:' . esc_attr($ct) . '">' . esc_html($ct) . '</a>' : '') . '</div></footer></body></html>';
    return $h;
}

function cs_login_page() {
    $root = wp_json_encode(rest_url('clubstudio/v1/'));
    $su = esc_url(home_url('/?clubify=inscription'));
    $js = 'const R=' . $root . ';const $=i=>document.getElementById(i);'
        . 'async function P(p,b){const r=await fetch(R+p,{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify(b)});let j={};try{j=await r.json()}catch(x){}return [r.ok,j]}'
        . '$("f").onsubmit=async e=>{e.preventDefault();$("m").textContent="";$("b").disabled=true;try{const c=$("code").value.trim(),a=await P("login",{id:$("id").value.trim(),code:c});'
        . 'if(a[0]&&a[1].url){try{localStorage.setItem("cs_code",c)}catch(x){}location.href=a[1].url;return}$("m").textContent=a[1].message||"Identifiant ou code incorrect."}catch(x){$("m").textContent="Connexion impossible."}$("b").disabled=false};'
        . '$("o").onclick=e=>{e.preventDefault();$("f").hidden=true;$("g").hidden=false};'
        . '$("g").onsubmit=async e=>{e.preventDefault();try{await P("recover",{email:$("em").value.trim()})}catch(x){}$("g").hidden=true;$("ok").hidden=false};';
    $h = cs_page_head('Clubify – Connexion') . cs_top('<a class="btn b2" href="' . $su . '">Essai gratuit</a>');
    $h .= '<div class="box"><div class="card"><h1>Se connecter</h1><p style="margin:0;color:#5B6B88">Accédez à votre club.</p>'
        . '<form id="f"><label>Identifiant du club ou e-mail<input type="text" id="id" autocomplete="username" required value="' . esc_attr(isset($_GET['c']) ? sanitize_key((string) $_GET['c']) : '') . '"></label>'
        . '<label>Code d’accès<input type="password" id="code" autocomplete="current-password" required></label><div class="msg" id="m" role="alert"></div>'
        . '<button class="btn b3 full" id="b" type="submit">Se connecter</button><a class="lk" href="#" id="o">Code oublié ?</a></form>'
        . '<form id="g" hidden><label>E-mail du responsable<input type="email" id="em" required></label><button class="btn b3 full" type="submit">Recevoir mes codes par e-mail</button></form>'
        . '<p id="ok" hidden style="color:#0F1B33">Si un club existe avec cet e-mail, ses codes viennent d’être envoyés. Pensez aux courriers indésirables.</p>'
        . '<a class="lk" href="' . $su . '">Pas encore de compte ? Essai gratuit</a></div></div><script>' . $js . '</script></body></html>';
    return $h;
}

/* ================= Pages publiques et rappels ================= */
/* ================= Application installable (PWA) ================= */
function cs_scope() {
    $p = wp_parse_url(home_url('/'), PHP_URL_PATH);
    return $p ? trailingslashit($p) : '/';
}
function cs_pwa_manifest($slug) {
    $all = cs_clubs();
    if (!isset($all[$slug])) { status_header(404); exit; }
    $name  = wp_strip_all_tags((string) ($all[$slug]['name'] ?? ''));
    $short = ($name !== '' && mb_strlen($name) <= 14) ? $name : 'Clubify';
    $ico   = function ($f) { return plugins_url('icons/' . $f, __FILE__); };
    $start = cs_app_url($slug);
    $m = [
        'id' => $start, 'name' => ($name !== '' ? $name . ' – ' : '') . 'Clubify', 'short_name' => $short,
        'description' => 'Visuels et réseaux sociaux du club.', 'lang' => 'fr', 'dir' => 'ltr',
        'start_url' => $start, 'scope' => home_url('/'), 'display' => 'standalone',
        'background_color' => '#EEF1F6', 'theme_color' => '#0F1B33', 'categories' => ['sports', 'productivity'],
        'icons' => [
            ['src' => $ico('icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $ico('icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $ico('icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
    ];
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Robots-Tag: noindex, nofollow');
    echo wp_json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}
/* Service worker : ne touche qu'aux pages de l'application (réseau d'abord, copie hors ligne en secours). */
function cs_pwa_sw() {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: no-cache');
    header('Service-Worker-Allowed: ' . cs_scope());
    echo <<<'JS'
const C='clubify-v1';
self.addEventListener('install',()=>self.skipWaiting());
self.addEventListener('activate',e=>e.waitUntil(caches.keys().then(k=>Promise.all(k.filter(n=>n.startsWith('clubify-')&&n!==C).map(n=>caches.delete(n)))).then(()=>self.clients.claim())));
self.addEventListener('fetch',e=>{
  const r=e.request;if(r.method!=='GET')return;
  const u=new URL(r.url);
  if(r.mode==='navigate'&&u.origin===location.origin&&u.searchParams.has('club_studio')){
    e.respondWith(fetch(r).then(res=>{if(res.ok){const cp=res.clone();caches.open(C).then(c=>c.put(r,cp))}return res}).catch(()=>caches.match(r).then(m=>m||new Response('<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width"><body style="font:16px system-ui;padding:24px;background:#EEF1F6;color:#0F1B33"><h1>Hors connexion</h1><p>Reconnecte-toi à Internet pour ouvrir Clubify.</p>',{headers:{'Content-Type':'text/html; charset=utf-8'}}))));
    return;
  }
  if(u.hostname==='fonts.googleapis.com'||u.hostname==='fonts.gstatic.com'){
    e.respondWith(caches.open(C).then(c=>c.match(r).then(m=>m||fetch(r).then(res=>{if(res.ok||res.type==='opaque')c.put(r,res.clone());return res}))));
  }
});
JS;
    exit;
}

add_action('template_redirect', function () {
    if (isset($_GET['clubify_sw'])) cs_pwa_sw();
    if (isset($_GET['clubify_manifest'])) cs_pwa_manifest(sanitize_key((string) $_GET['clubify_manifest']));
    if (isset($_GET['club_studio'])) {
        $all  = cs_clubs();
        $slug = isset($_GET['club']) ? sanitize_key((string) $_GET['club']) : '';
        if ($slug === '' && count($all) === 1) { reset($all); $slug = (string) key($all); }
        if ($slug === '' || !isset($all[$slug])) wp_die('Lien invalide.', 'Clubify', ['response' => 404]);
        $file = plugin_dir_path(__FILE__) . 'app.html';
        if (!is_readable($file)) return;
        $cfg  = '<script>window.CS_API=' . wp_json_encode(['root' => esc_url_raw(rest_url('clubstudio/v1/')), 'club' => $slug, 'login' => home_url('/?clubify=connexion'),
                 'sw' => add_query_arg('clubify_sw', '1', home_url('/')), 'scope' => cs_scope()]) . ';</script>';
        $title = wp_strip_all_tags((string) ($all[$slug]['name'] ?? 'Clubify'));
        $head = '<link rel="manifest" href="' . esc_url(add_query_arg('clubify_manifest', $slug, home_url('/'))) . '">'
              . '<link rel="icon" type="image/png" sizes="192x192" href="' . esc_url(plugins_url('icons/icon-192.png', __FILE__)) . '">'
              . '<link rel="apple-touch-icon" href="' . esc_url(plugins_url('icons/apple-touch-icon.png', __FILE__)) . '">'
              . '<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">'
              . '<meta name="apple-mobile-web-app-status-bar-style" content="black">'
              . '<meta name="apple-mobile-web-app-title" content="' . esc_attr(mb_strlen($title) <= 14 ? $title : 'Clubify') . '">';
        $html = str_replace(['<!--CS_CONFIG-->', '<!--CS_HEAD-->'], [$cfg, $head], file_get_contents($file));
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        echo $html;
        exit;
    }
    $pg = isset($_GET['clubify']) ? (string) $_GET['clubify'] : '';
    if (!$pg && cs_set('home') && function_exists('is_front_page') && is_front_page()) $pg = 'accueil';
    $pages = ['inscription' => 'cs_signup_page', 'accueil' => 'cs_landing', 'connexion' => 'cs_login_page'];
    if (isset($pages[$pg])) {
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo call_user_func($pages[$pg]);
        exit;
    }
});

add_shortcode('club_studio', function ($atts) {
    $a = shortcode_atts(['club' => ''], $atts);
    $u = esc_url(cs_app_url(sanitize_key($a['club'])));
    return '<iframe src="' . $u . '" style="width:100%;min-height:1900px;border:0" title="Clubify" allow="clipboard-write; web-share"></iframe>'
         . '<p><a href="' . $u . '" target="_blank" rel="noopener">Ouvrir en plein écran</a></p>';
});
add_shortcode('clubify_inscription', function () {
    $u = esc_url(home_url('/?clubify=inscription'));
    return '<iframe src="' . $u . '" style="width:100%;min-height:620px;border:0" title="Essai gratuit Clubify"></iframe>';
});

add_action('init', function () {
    if (!wp_next_scheduled('clubify_daily')) wp_schedule_event(time() + 3600, 'daily', 'clubify_daily');
});
add_action('clubify_daily', 'cs_daily');
function cs_daily() {
    $all = cs_clubs();
    $lim = gmdate('Y-m-d', time() + 3 * DAY_IN_SECONDS);
    $today = gmdate('Y-m-d');
    $ch = false;
    foreach ($all as $s => $c) {
        $exp = (string) ($c['exp'] ?? '');
        if (!empty($c['paid']) || empty($c['email']) || $exp === '' || ($c['remind'] ?? '') === $exp) continue;
        if ($exp >= $today && $exp <= $lim) {
            cs_mail($c['email'], 'Votre essai Clubify se termine bientôt',
                "Bonjour,\n\nVotre essai gratuit se termine le " . cs_fdate($exp) . ".\nPour continuer sans interruption, ouvrez l'application puis « Mon club » > « S'abonner » :\n" . cs_app_url($s) . "\n\nClubify");
            $all[$s]['remind'] = $exp;
            $ch = true;
        }
    }
    if ($ch) cs_save($all);
}

/* ================= Administration : Réglages > Clubify ================= */
add_action('admin_menu', function () {
    add_options_page('Clubify', 'Clubify', 'manage_options', 'club-studio', 'cs_admin');
    add_options_page('Clubify – Règlements', 'Clubify règlements', 'manage_options', 'clubify-reglements', 'cs_admin_pay');
});

function cs_admin() {
    if (!current_user_can('manage_options')) return;
    $all = cs_clubs();
    $msg = '';
    $dre = '/^\d{4}-\d{2}-\d{2}$/';
    if (isset($_POST['cs_cfg']) && check_admin_referer('cs_cfg')) {
        $o = get_option(CS_SET, []);
        $o = is_array($o) ? $o : [];
        $sk = trim(sanitize_text_field(wp_unslash($_POST['sk'] ?? '')));
        $wh = trim(sanitize_text_field(wp_unslash($_POST['whsec'] ?? '')));
        if ($sk !== '') $o['sk'] = $sk;
        if ($wh !== '') $o['whsec'] = $wh;
        $o['home'] = empty($_POST['home']) ? 0 : 1;
        foreach (['price_month', 'price_year', 'label_month', 'label_year', 'from', 'cgu', 'contact'] as $f) {
            $o[$f] = sanitize_text_field(wp_unslash($_POST[$f] ?? ''));
        }
        $o['trial'] = max(1, min(90, (int) ($_POST['trial'] ?? 15)));
        $o['grace'] = max(0, min(14, (int) ($_POST['grace'] ?? 3)));
        update_option(CS_SET, $o);
        $msg = '<div class="notice notice-success"><p>Réglages enregistrés.</p></div>';
    }
    if (isset($_POST['cs_add']) && check_admin_referer('cs_add')) {
        $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
        $slug = sanitize_title(wp_unslash($_POST['slug'] ?? ''));
        if ($slug === '') $slug = sanitize_title($name);
        $exp = sanitize_text_field(wp_unslash($_POST['exp'] ?? ''));
        if ($name === '' || $slug === '' || isset($all[$slug])) {
            $msg = '<div class="notice notice-error"><p>Nom manquant ou club déjà existant.</p></div>';
        } else {
            $all[$slug] = cs_new_club($name, '', preg_match($dre, $exp) ? $exp : gmdate('Y-m-d', time() + (int) cs_set('trial') * DAY_IN_SECONDS));
            cs_save($all);
            $msg = '<div class="notice notice-success"><p>Club créé.</p></div>';
        }
    }
    if (isset($_POST['cs_ext']) && check_admin_referer('cs_ext')) {
        $s = sanitize_key($_POST['slug'] ?? '');
        $exp = sanitize_text_field(wp_unslash($_POST['exp'] ?? ''));
        if (isset($all[$s]) && preg_match($dre, $exp)) {
            $all[$s]['exp'] = $exp;
            cs_save($all);
            $msg = '<div class="notice notice-success"><p>Date d\'expiration mise à jour.</p></div>';
        }
    }
    if (isset($_POST['cs_del']) && check_admin_referer('cs_del')) {
        $s = sanitize_key($_POST['slug'] ?? '');
        if (isset($all[$s])) {
            unset($all[$s]);
            cs_save($all);
            delete_option('club_studio_d_' . $s);
            $msg = '<div class="notice notice-success"><p>Club supprimé.</p></div>';
        }
    }
    $S = cs_set();
    $in = function ($n, $v, $t = 'text', $w = 'regular-text') { return '<input type="' . $t . '" name="' . $n . '" value="' . esc_attr($v) . '" class="' . $w . '" autocomplete="off">'; };
    echo '<div class="wrap"><h1>Clubify</h1>' . $msg;
    echo '<h2>Paiement Stripe et essai</h2><form method="post">';
    wp_nonce_field('cs_cfg');
    echo '<table class="form-table">'
       . '<tr><th>Clé secrète Stripe</th><td>' . $in('sk', '', 'password') . '<p class="description">' . ($S['sk'] !== '' ? 'Une clé est enregistrée. Laissez vide pour la conserver.' : 'sk_test_… ou sk_live_… (ou clé restreinte)') . '</p></td></tr>'
       . '<tr><th>Secret du webhook</th><td>' . $in('whsec', '', 'password') . '<p class="description">' . ($S['whsec'] !== '' ? 'Un secret est enregistré. Laissez vide pour le conserver.' : 'whsec_…') . '</p></td></tr>'
       . '<tr><th>Identifiant du prix mensuel</th><td>' . $in('price_month', $S['price_month']) . ' ' . $in('label_month', $S['label_month'], 'text', '') . '</td></tr>'
       . '<tr><th>Identifiant du prix annuel</th><td>' . $in('price_year', $S['price_year']) . ' ' . $in('label_year', $S['label_year'], 'text', '') . '</td></tr>'
       . '<tr><th>Jours d\'essai</th><td>' . $in('trial', (string) $S['trial'], 'number', 'small-text') . '</td></tr>'
       . '<tr><th>Jours de grâce après échéance</th><td>' . $in('grace', (string) $S['grace'], 'number', 'small-text') . '</td></tr>'
       . '<tr><th>E-mail expéditeur</th><td>' . $in('from', $S['from']) . '</td></tr>'
       . '<tr><th>Lien des conditions d\'utilisation</th><td>' . $in('cgu', $S['cgu']) . '</td></tr>'
       . '<tr><th>E-mail de contact public</th><td>' . $in('contact', $S['contact']) . '</td></tr>'
       . '<tr><th>Page d\'accueil</th><td><label><input type="checkbox" name="home" value="1"' . (!empty($S['home']) ? ' checked' : '') . '> Afficher la page Clubify à la racine du site (à cocher seulement sur un domaine dédié)</label></td></tr></table>';
    submit_button('Enregistrer', 'primary', 'cs_cfg');
    echo '</form><p>URL du webhook à saisir dans Stripe : <code>' . esc_html(rest_url('clubstudio/v1/stripe')) . '</code><br>Événements : <code>checkout.session.completed</code>, <code>invoice.paid</code>, <code>invoice.payment_failed</code>, <code>customer.subscription.deleted</code><br>'
       . 'Pages publiques : accueil <code>' . esc_html(home_url('/?clubify=accueil')) . '</code>, connexion <code>' . esc_html(home_url('/?clubify=connexion')) . '</code>, essai gratuit <code>' . esc_html(home_url('/?clubify=inscription')) . '</code></p>';
    echo '<h2>Ajouter un club à la main</h2><form method="post">';
    wp_nonce_field('cs_add');
    echo '<p><input name="name" placeholder="Nom du club" class="regular-text" required> <input name="slug" placeholder="identifiant (facultatif)"> '
       . '<input name="exp" type="date" title="Fin d\'essai ou d\'abonnement (vide = essai standard)"> <button class="button button-primary" name="cs_add" value="1">Créer</button></p></form>';
    echo '<h2>Clubs</h2>';
    if (!$all) echo '<p>Aucun club pour l\'instant.</p>';
    foreach ($all as $slug => $c) {
        $exp = (string) ($c['exp'] ?? '');
        $expired = $exp !== '' && $exp < gmdate('Y-m-d');
        $st = !empty($c['paid']) ? 'abonné' : 'essai';
        echo '<div style="background:#fff;border:1px solid #ccd0d4;padding:12px 16px;margin:0 0 12px;max-width:780px">';
        echo '<h3 style="margin:0 0 6px">' . esc_html($c['name']) . ' <span style="font-weight:400;color:#50575e">— ' . esc_html($st) . '</span>' . ($expired ? ' <span style="color:#b32d2e">— expiré</span>' : '') . '</h3>';
        if (!empty($c['email'])) echo '<p style="margin:4px 0">Contact : ' . esc_html($c['email']) . '</p>';
        if (!empty($c['created'])) echo '<p style="margin:4px 0">Inscrit le ' . esc_html(cs_fdate((string) $c['created'])) . '</p>';
        echo '<p style="margin:4px 0">Lien : <code>' . esc_html(cs_app_url($slug)) . '</code></p>';
        echo '<p style="margin:4px 0">Code dirigeant : <code>' . esc_html((string) ($c['admin'] ?? '')) . '</code>'
           . (($c['view'] ?? '') !== '' ? ' &nbsp; Code coach : <code>' . esc_html((string) $c['view']) . '</code>' : '') . '</p>';
        echo '<form method="post" style="display:inline">';
        wp_nonce_field('cs_ext');
        echo '<input type="hidden" name="slug" value="' . esc_attr($slug) . '"> Fin : <input type="date" name="exp" value="' . esc_attr($exp) . '"> '
           . '<button class="button" name="cs_ext" value="1">Enregistrer</button></form> ';
        echo '<form method="post" style="display:inline" onsubmit="return confirm(\'Supprimer ce club et ses données ?\')">';
        wp_nonce_field('cs_del');
        echo '<input type="hidden" name="slug" value="' . esc_attr($slug) . '"><button class="button" name="cs_del" value="1">Supprimer</button></form></div>';
    }
    echo '<p>Shortcode pour une page du site : <code>[club_studio club="identifiant"]</code></p></div>';
}
