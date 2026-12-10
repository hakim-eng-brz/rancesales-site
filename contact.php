<?php
// Reçoit le formulaire de demande de devis et l'envoie à commercial@rancesales.com.
declare(strict_types=1);

$to = 'commercial@rancesales.com';

// Limites : une demande toutes les 30 secondes par adresse IP,
// et au maximum 20 demandes par heure pour l'ensemble du site.
const MAX_PAR_HEURE = 20;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /contact/');
    exit;
}

$lang = (($_POST['lang'] ?? 'fr') === 'en') ? 'en' : 'fr';
$back = $lang === 'en' ? '/en/contact/' : '/contact/';
$thanks = $lang === 'en' ? '/en/thanks/' : '/merci/';

// Champ piège anti-robots : rempli uniquement par les robots.
if (!empty($_POST['website'])) {
    header('Location: ' . $thanks);
    exit;
}

function field(string $key, int $max = 200): string
{
    $value = trim((string)($_POST[$key] ?? ''));
    $value = str_replace(["\r", "\n"], ' ', $value);
    return mb_substr($value, 0, $max);
}

$name = field('name', 120);
$company = field('company', 160);
$country = field('country', 40);
$email = filter_var(field('email', 200), FILTER_VALIDATE_EMAIL);
$phone = field('phone', 60);
$product = field('product', 120);
$volume = field('volume', 160);
$whatsapp = !empty($_POST['whatsapp']) ? 'Oui' : 'Non';
$message = mb_substr(trim((string)($_POST['message'] ?? '')), 0, 5000);

if ($name === '' || $email === false || $country === '') {
    header('Location: ' . $back . '?erreur=1#devis');
    exit;
}

// Verrou par IP posé AVANT l'envoi (empêche les requêtes simultanées).
$verrou = sys_get_temp_dir() . '/rancesales_contact_' . md5($_SERVER['REMOTE_ADDR'] ?? 'inconnue');
$f = fopen($verrou, 'c');
if ($f === false || !flock($f, LOCK_EX | LOCK_NB)) {
    header('Location: ' . $back . '?erreur=1#devis');
    exit;
}
clearstatcache(true, $verrou);
if (filesize($verrou) > 0 && (time() - filemtime($verrou)) < 30) {
    header('Location: ' . $back . '?erreur=1#devis');
    exit;
}
ftruncate($f, 0);
fwrite($f, '1');
fflush($f);

// Plafond global par heure.
$compteur = sys_get_temp_dir() . '/rancesales_contact_global_' . date('YmdH');
$g = fopen($compteur, 'c+');
if ($g !== false && flock($g, LOCK_EX)) {
    $n = (int)stream_get_contents($g);
    if ($n >= MAX_PAR_HEURE) {
        @unlink($verrou);
        header('Location: ' . $back . '?erreur=1#devis');
        exit;
    }
    ftruncate($g, 0);
    rewind($g);
    fwrite($g, (string)($n + 1));
    fflush($g);
}

$subjectText = 'Demande de devis : ' . ($company !== '' ? $company : $name) . ' (' . $country . ')';
$subject = '=?UTF-8?B?' . base64_encode($subjectText) . '?=';

$body = "Nouvelle demande de devis depuis rancesales.com ($lang)\n\n"
    . "Nom : $name\n"
    . "Société : $company\n"
    . "Pays : $country\n"
    . "E-mail : $email\n"
    . "Téléphone : $phone\n"
    . "Recontact WhatsApp : $whatsapp\n"
    . "Produit : $product\n"
    . "Volume : $volume\n\n"
    . "Message :\n$message\n";

$headers = [
    'From: Site Rance Sales <no-reply@rancesales.com>',
    'Reply-To: ' . $email,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
];

$sent = mail($to, $subject, $body, implode("\r\n", $headers));
if (!$sent) {
    // Échec d'envoi : on libère le verrou pour permettre un nouvel essai.
    @unlink($verrou);
}
header('Location: ' . ($sent ? $thanks : $back . '?erreur=1#devis'));
exit;
