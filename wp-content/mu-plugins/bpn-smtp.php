<?php
/**
 * Plugin Name: BPN SMTP (AzureComm)
 * Description: Erzwingt SMTP-Versand über PHPMailer; liest Config aus ENV, ini_get oder .user.ini; loggt Debug/Fehler.
 * Author: BPN
 */

if (!defined('ABSPATH')) exit;

/**
 * Konfig-Resolver: ENV -> ini_get -> .user.ini
 * .user.ini Kandidaten: ABSPATH, parent(ABSPATH), DOCUMENT_ROOT
 */
function bpn_cfg($keys, $fallback = null) {
    static $userIni = null;
    if (!is_array($keys)) $keys = [$keys];

    // 1) ENV
    foreach ($keys as $k) {
        $v = getenv($k);
        if ($v !== false && $v !== '') return trim($v, " \t\n\r\0\x0B\"'");
    }

    // 2) ini_get (SiteGround lädt oft .user.ini automatisch in ini_get())
    foreach ($keys as $k) {
        $v = ini_get($k);
        if ($v !== false && $v !== '') return trim($v, " \t\n\r\0\x0B\"'");
    }

    // 3) .user.ini selbst parsen (einmalig cachen)
    if ($userIni === null) {
        $candidates = array_unique(array_filter([
            defined('ABSPATH') ? rtrim(ABSPATH, '/\\') . '/.user.ini' : null,
            defined('ABSPATH') ? dirname(rtrim(ABSPATH, '/\\')) . '/.user.ini' : null,
            isset($_SERVER['DOCUMENT_ROOT']) ? rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/.user.ini' : null,
        ]));
        foreach ($candidates as $path) {
            if (@is_readable($path)) {
                $parsed = @parse_ini_file($path, false, INI_SCANNER_RAW);
                if (is_array($parsed)) { $userIni = $parsed; break; }
            }
        }
        if ($userIni === null) $userIni = []; // leeres Cache-Array
    }
    foreach ($keys as $k) {
        if (isset($userIni[$k]) && $userIni[$k] !== '') return trim($userIni[$k], " \t\n\r\0\x0B\"'");
    }

    return $fallback;
}

/**
 * Haupt-Setup: phpmailer_init
 */
add_action('phpmailer_init', function($phpmailer) {
    // ---- Konfig lesen (mehrere Aliase unterstützt) ----
    $host   = bpn_cfg(['BPN_SMTP_HOST','bpn.smtp_host','SMTP_HOST','smtp.host']);
    $port   = (int) bpn_cfg(['BPN_SMTP_PORT','bpn.smtp_port','SMTP_PORT','smtp.port'], 587);
    $user   = bpn_cfg(['BPN_SMTP_USER','bpn.smtp_user','SMTP_USER','smtp.user']);
    $pass   = bpn_cfg(['BPN_SMTP_PASS','bpn.smtp_pass','SMTP_PASS','smtp.pass']);
    $secure = strtolower(bpn_cfg(['BPN_SMTP_SECURE','bpn.smtp_secure','SMTP_SECURE','smtp.secure'], 'tls')); // tls|ssl|starttls
    $from   = bpn_cfg(['BPN_SMTP_FROM','bpn.smtp_from','SMTP_FROM','smtp.from']);
    $fname  = bpn_cfg(['BPN_SMTP_FROM_NAME','bpn.smtp_from_name','SMTP_FROM_NAME','smtp.from_name'], get_bloginfo('name'));
    $debug  = (int) bpn_cfg(['BPN_SMTP_DEBUG','bpn.smtp_debug','SMTP_DEBUG'], 1); // 0..4

    // Pflichtfelder prüfen
    if (empty($host) || empty($user) || empty($pass)) {
        error_log('[BPN SMTP] FEHLENDE KONFIG: host/user/pass erforderlich. Abbruch – WordPress nutzt dann die Standard-Mail.');
        return;
    }

    // ---- SMTP erzwingen ----
    $phpmailer->isSMTP();
    $phpmailer->Host       = $host;
    $phpmailer->Port       = $port ?: 587;
    $phpmailer->SMTPAuth   = true;
    $phpmailer->Username   = $user;
    $phpmailer->Password   = $pass;

    // Encryption
    // PHPMailer Konstanten sind im WP-Autoload vorhanden.
    if ($secure === 'ssl' || $secure === 'smtps') {
        $phpmailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
        if (empty($port)) $phpmailer->Port = 465;
    } else { // tls/starttls/sonstiges -> STARTTLS
        $phpmailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        if (empty($port)) $phpmailer->Port = 587;
    }

    // From setzen (Unterdrücke Auto-Rewrite)
    if (!empty($from)) {
        $phpmailer->setFrom($from, $fname, false);
    }

    // Debug ins error_log
    $phpmailer->SMTPDebug   = $debug; // 0 = aus, 2 = Kommando/Antwort
    $phpmailer->Debugoutput = function($str, $level) {
        error_log('[BPN SMTP][debug]['.$level.'] '.$str);
    };

    error_log(sprintf('[BPN SMTP] Aktiv: host=%s port=%s secure=%s user=%s from=%s',
        $phpmailer->Host,
        $phpmailer->Port,
        ($secure ?: 'tls'),
        $phpmailer->Username ? '***' : '(leer)',
        $from ?: '(leer)'
    ));
});

/**
 * Erfolg/Fehler sauber loggen
 */
add_action('wp_mail_succeeded', function($mail_data) {
    error_log('[BPN SMTP] wp_mail_succeeded to=' . implode(',', (array)$mail_data['to']));
});
add_action('wp_mail_failed', function($wp_error) {
    error_log('[BPN SMTP] wp_mail_failed: ' . $wp_error->get_error_message());
    $data = $wp_error->get_error_data();
    if ($data) error_log('[BPN SMTP] fail data: ' . print_r($data, true));
});

/**
 * Absender-Defaults (falls WP oder Plugins überschreiben, erzwingen wir unsere Werte)
 */
add_filter('wp_mail_from', function($email){
    $from = bpn_cfg(['BPN_SMTP_FROM','bpn.smtp_from','SMTP_FROM','smtp.from']);
    return filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : $email;
});
add_filter('wp_mail_from_name', function($name){
    $fname = bpn_cfg(['BPN_SMTP_FROM_NAME','bpn.smtp_from_name','SMTP_FROM_NAME','smtp.from_name']);
    return !empty($fname) ? $fname : $name;
});