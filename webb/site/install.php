<?php
declare(strict_types=1);
/*
 * Installation: skapar tabellerna, första slingan och första administratören.
 * Öppna https://<adress>/install.php?nyckel=<install_nyckel från config.php>.
 * TA BORT FILEN när installationen är klar.
 */
require __DIR__ . '/app/karna.php';
date_default_timezone_set(konfig('tidszon'));
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

if (!hash_equals((string)konfig('install_nyckel'), (string)($_GET['nyckel'] ?? '')) || str_starts_with((string)konfig('install_nyckel'), 'BYT-')) {
    http_response_code(403);
    exit('Fel installationsnyckel, eller så har install_nyckel inte bytts i config.php.');
}

$meddelanden = [];
$fel = [];
try {
    if (version_compare(PHP_VERSION, '8.1', '<')) {
        $fel[] = 'PHP 8.1 eller senare krävs (servern har ' . PHP_VERSION . ').';
    }
    foreach (['pdo_mysql', 'zip', 'mbstring', 'curl', 'simplexml'] as $ext) {
        if (!extension_loaded($ext)) {
            $fel[] = "PHP-tillägget $ext saknas.";
        }
    }
    if (!$fel) {
        $sql = file_get_contents(__DIR__ . '/sql/schema.sql');
        $sql = preg_replace('/--[^\n]*/', '', $sql); // ta bort alla kommentarer (de kan innehålla semikolon)
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $sats) {
            db()->exec($sats);
        }
        $meddelanden[] = 'Tabellerna är skapade (befintliga lämnades orörda).';
        if (installning('schemaversion') === '' && (int)varde('SELECT COUNT(*) FROM slingor') === 0) {
            satt_installning('schemaversion', '24'); // ny installation: schema.sql är redan senaste versionen
        }

        $vard = strtolower((string)parse_url(konfig('bas_url'), PHP_URL_HOST));
        if (!varde('SELECT COUNT(*) FROM slingor')) {
            q('INSERT INTO slingor (slug, namn, ort, pris_vuxen, skapad) VALUES (?, ?, ?, 30, ?)', [konfig('standard_slinga'), 'Ronneby-tipset', 'Ronneby', nu_sql()]);
            $meddelanden[] = 'Slingan "Ronneby-tipset" är skapad.';
        }
        $slinga_id = (int)varde('SELECT id FROM slingor WHERE slug = ?', [konfig('standard_slinga')]);
        if ($vard && $slinga_id) {
            q('INSERT IGNORE INTO slinga_vardar (vard, slinga_id) VALUES (?, ?)', [$vard, $slinga_id]);
        }
        foreach (['data', 'data/bilder', 'data/logg', 'media'] as $m) {
            if (!is_dir(__DIR__ . "/$m")) {
                mkdir(__DIR__ . "/$m", 0775, true);
            }
        }
        if (!is_writable(__DIR__ . '/data') || !is_writable(__DIR__ . '/media')) {
            $fel[] = 'Mapparna data/ och media/ måste vara skrivbara för PHP.';
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !varde('SELECT COUNT(*) FROM admins')) {
            $e = mb_strtolower(trim((string)($_POST['epost'] ?? '')));
            $l = (string)($_POST['losen'] ?? '');
            if (filter_var($e, FILTER_VALIDATE_EMAIL) && strlen($l) >= 12) {
                q('INSERT INTO admins (epost, namn, losen_hash, slinga_id, skapad) VALUES (?, ?, ?, NULL, ?)',
                    [$e, trim((string)($_POST['namn'] ?? 'Admin')), password_hash($l, PASSWORD_DEFAULT), nu_sql()]);
                $meddelanden[] = 'Huvudadministratören är skapad.';
            } else {
                $fel[] = 'Ange en giltig e-post och ett lösenord på minst 12 tecken.';
            }
        }
    }
} catch (Throwable $ex) {
    $fel[] = 'Fel: ' . $ex->getMessage();
}
$har_admin = 0;
try {
    $har_admin = (int)varde('SELECT COUNT(*) FROM admins');
} catch (Throwable $e) {
}
?><!DOCTYPE html>
<html lang="sv"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Installation</title>
<style>body{font-family:system-ui,sans-serif;max-width:40em;margin:2em auto;padding:0 1em}.fel{color:#b00020}.ok{color:#1b7a3a}label{display:block;margin:.8em 0}input{width:100%;padding:.5em;font-size:1em}button{padding:.6em 1.2em;font-size:1em}</style>
</head><body>
<h1>Installation av Veckotipset</h1>
<p>PHP <?= h(PHP_VERSION) ?></p>
<?php foreach ($meddelanden as $m): ?><p class="ok">✓ <?= h($m) ?></p><?php endforeach; ?>
<?php foreach ($fel as $m): ?><p class="fel">✗ <?= h($m) ?></p><?php endforeach; ?>
<?php if (!$fel && !$har_admin): ?>
<h2>Skapa huvudadministratör</h2>
<form method="post">
  <label>Namn <input name="namn" required></label>
  <label>E-post <input type="email" name="epost" required></label>
  <label>Lösenord (minst 12 tecken) <input type="password" name="losen" minlength="12" required></label>
  <button>Skapa</button>
</form>
<?php elseif (!$fel): ?>
<h2>Klart!</h2>
<p><strong>Ta bort install.php från servern nu.</strong> Logga sedan in på <a href="<?= h(url('/admin')) ?>">admin</a>, skapa lapparna och ladda upp veckans frågor.</p>
<?php endif; ?>
</body></html>
