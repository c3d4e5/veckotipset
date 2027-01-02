<?php
declare(strict_types=1);

require __DIR__ . '/app/karna.php';
require __DIR__ . '/app/vy.php';
require __DIR__ . '/app/epost.php';
require __DIR__ . '/app/betalning.php';
require __DIR__ . '/app/poang.php';
require __DIR__ . '/app/sidor.php';
require __DIR__ . '/app/jobb.php';
require __DIR__ . '/app/skyddsnat.php';
require __DIR__ . '/app/push.php';
require __DIR__ . '/app/quiz.php';
require __DIR__ . '/app/quizbank.php';
require __DIR__ . '/app/quizbilder.php';

date_default_timezone_set(konfig('tidszon'));
mb_internal_encoding('UTF-8');

$vag = '/' . trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
$bas = rtrim((string)parse_url(konfig('bas_url'), PHP_URL_PATH), '/');
if ($bas !== '' && str_starts_with($vag, $bas)) {
    $vag = '/' . trim(substr($vag, strlen($bas)), '/');
}
$metod = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Kör schemalagda jobb i bakgrunden efter svaret, högst var 10:e minut (ifall cron saknas på webbhotellet).
register_shutdown_function(function () {
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    try {
        kor_jobb();
    } catch (Throwable $e) {
        logg('jobbfel: ' . $e->getMessage());
    }
});

try {
    migrera();
    if (str_starts_with($vag, '/admin')) {
        require __DIR__ . '/app/admin.php';
        require __DIR__ . '/app/admin_drift.php';
        require __DIR__ . '/app/veckopaket.php';
        require __DIR__ . '/app/granska.php';
        admin_valj_tips(); // vilket tips admin arbetar med (lokal admin: alltid sitt eget)
        if (preg_match('~^/admin/(fragor|forhandsvisa|tips)(/|$)~', $vag)) {
            krav_huvudadmin(); // de gemensamma frågorna och tipsen sköts bara av huvudadmin
        }
        match (true) {
            $vag === '/admin/tips' => admin_tips(),
            $vag === '/admin/inbjudan' => admin_inbjudan(),
            $vag === '/admin/granska' => admin_granska(),
            $vag === '/admin/granska/bildsok' => admin_bildsok(),
            $vag === '/admin' => admin_oversikt(),
            $vag === '/admin/logga-in' => admin_logga_in(),
            $vag === '/admin/logga-ut' => admin_logga_ut(),
            $vag === '/admin/fragor' => admin_fragor(),
            $vag === '/admin/forhandsvisa' => admin_forhandsvisa(),
            $vag === '/admin/lappar' => admin_lappar(),
            $vag === '/admin/lappar/uppsattning' => admin_uppsattning(),
            $vag === '/admin/lappar/skriv-ut' => admin_skriv_ut_lappar(),
            $vag === '/admin/svar' => admin_svar(),
            $vag === '/admin/karta' => admin_karta(),
            $vag === '/admin/resultat' => admin_resultat(),
            $vag === '/admin/resultat/deltagare' => admin_resultat_deltagare(),
            $vag === '/admin/deltagare' => admin_deltagare(),
            $vag === '/admin/betalningar' => admin_betalningar(),
            $vag === '/admin/bilder' => admin_bilder(),
            $vag === '/admin/forslag' => admin_forslag(),
            $vag === '/admin/andamal' => admin_andamal(),
            $vag === '/admin/installningar' => admin_installningar(),
            $vag === '/admin/quiz' => admin_quiz(),
            $vag === '/admin/quiz/redigera' => admin_quiz_redigera(),
            $vag === '/admin/quiz/affisch' => admin_quiz_affisch(),
            $vag === '/admin/quiz/resultat' => admin_quiz_resultat(),
            $vag === '/admin/quiz/bank' => admin_quizbank(),
            $vag === '/admin/quiz/land' => admin_quiz_land(),
            $vag === '/admin/quiz/sok-plats' => admin_quiz_sok_plats(),
            default => felsida(404, 'Sidan finns inte', ''),
        };
        exit;
    }

    // ---- Adresser utanför tipsen (agenter, cron, Swish)
    if (preg_match('~^/api/bild/(\d+)/([^/]+)$~', $vag, $m)) {
        require __DIR__ . '/app/admin_drift.php';
        api_bild_fil((int)$m[1], rawurldecode($m[2]));
    }
    $global = match ($vag) {
        '/api/sammanstallning' => function () {
            require __DIR__ . '/app/admin_drift.php';
            if (($t = rad('SELECT * FROM slingor WHERE slug = ?', [(string)($_GET['tips'] ?? '')]))) {
                satt_slinga($t);
            }
            api_sammanstallning();
        },
        '/api/push/meddelande' => fn() => api_push_meddelande(), // appens service worker hämtar notisens text
        '/manifest.webmanifest' => fn() => sida_manifest(), // appen är gemensam för alla tips (Veckotipset)
        '/swish/callback' => function () {
            swish_callback(json_decode(file_get_contents('php://input') ?: '', true) ?: []);
            http_response_code(200);
        },
        '/api/agent/veckopaket' => function () use ($metod) {
            if ($metod !== 'POST') {
                json_svar(['fel' => 'POST krävs'], 405);
            }
            require __DIR__ . '/app/veckopaket.php';
            api_agent_veckopaket();
        },
        // Granskningsagenten är klar med veckans omgång: rapporten sparas, rundan markeras granskad och admin mejlas
        '/api/agent/granskad' => function () use ($metod) {
            if ($metod !== 'POST') {
                json_svar(['fel' => 'POST krävs'], 405);
            }
            require __DIR__ . '/app/veckopaket.php';
            require __DIR__ . '/app/granska.php';
            api_agent_granskad();
        },
        '/api/agent/granskning' => function () {
            require __DIR__ . '/app/veckopaket.php';
            require __DIR__ . '/app/granska.php';
            api_agent_granskning();
        },
        // Quizbeställningar: frågeagenten hämtar öppna beställningar och levererar frågorna en i taget
        '/api/agent/quizbestallningar' => fn() => api_agent_quizbestallningar(),
        '/api/agent/quizfraga' => fn() => $metod === 'POST' ? api_agent_quizfraga() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/agent/quizklar' => fn() => $metod === 'POST' ? api_agent_quizklar() : json_svar(['fel' => 'POST krävs'], 405),
        // Sociala medier-agenten i molnet (2026-12-21): GET tipsets uppgifter, POST mejlar inläggen till tipsets admins
        '/api/agent/socialt' => function () use ($metod) {
            require __DIR__ . '/app/socialt.php';
            api_agent_socialt($metod);
        },
        '/api/agent/tips' => function () {
            require __DIR__ . '/app/veckopaket.php';
            require __DIR__ . '/app/granska.php';
            api_agent_tips();
        },
        '/jobb' => function () {
            if (!hash_equals((string)konfig('jobb_nyckel'), (string)($_GET['nyckel'] ?? ''))) {
                http_response_code(403);
                exit('Fel nyckel');
            }
            header('Content-Type: text/plain; charset=utf-8');
            echo implode("\n", kor_jobb(true)) ?: 'Inget att göra.';
        },
        default => null,
    };
    if ($global) {
        $global();
        exit;
    }

    // ---- Tipsets sökväg: /ronneby/… Resten av adressen avgör sidan.
    if (preg_match('~^/([a-z0-9-]+)(/.*)?$~', $vag, $m) && giltig_sokvag($m[1])
        && ($tips = rad('SELECT * FROM slingor WHERE slug = ?', [$m[1]]))) {
        satt_slinga($tips);
        $vag = $m[2] ?? '/';
        // Ett vilande tips stänger promenaden, men egna quiz (och inloggning till dem) fungerar ändå
        if (!$tips['aktiv'] && !preg_match('~^/(q/|api/quiz/|logga-in$|in$|logga-ut$|villkor$)~', $vag)) {
            felsida(200, 'Tipset är vilande', h($tips['namn']) . ' är inte igång just nu. <a href="' . h(rtrim(konfig('bas_url'), '/') . '/') . '">Se alla tipspromenader</a>.');
        }
        if ($metod === 'GET' && ($_COOKIE['vt_tips'] ?? '') !== $tips['slug']) {
            // Kom ihåg tipset, så att gamla länkar utan sökväg hamnar rätt
            setcookie('vt_tips', $tips['slug'], ['expires' => time() + 365 * 86400, 'path' => '/', 'secure' => str_starts_with(konfig('bas_url'), 'https'),
                'httponly' => true, 'samesite' => 'Lax']);
        }
    } elseif ($vag === '/') {
        sida_alla_tips();
        exit;
    } elseif (!preg_match('~^/(p/|test|resultat|registrera$|redo$|betala$|betald$|avslut$|ikapp$|logga-in$|in$|logga-ut$|mina-sidor$|villkor$|donationer$|avregistrera$|q/|api/(svar|visa|bild)$)~', $vag)) {
        $GLOBALS['vt_hem'] = true;
        felsida(404, 'Sidan finns inte', 'Adressen finns inte. <a href="' . h(url('/')) . '">Se alla tipspromenader</a>.');
    } else {
        // Adress utan tips (gamla länkar och mejl): lappens tips, annars det senast besökta, annars standardtipset
        $slug = null;
        if (preg_match('~^/p/([A-Za-z0-9]{4,16})$~', $vag, $m)) {
            $slug = varde('SELECT s.slug FROM lappar l JOIN slingor s ON s.id = l.slinga_id WHERE l.kod = ?', [$m[1]]);
        }
        if (preg_match('~^/q/([a-z0-9]{6,12})~', $vag, $m)) {
            $slug = varde('SELECT s.slug FROM quiz q JOIN slingor s ON s.id = q.slinga_id WHERE q.kod = ?', [$m[1]]) ?: null;
        }
        $slug ??= varde('SELECT slug FROM slingor WHERE slug = ? AND aktiv = 1', [(string)($_COOKIE['vt_tips'] ?? '')]);
        $slug ??= (string)konfig('standard_slinga');
        $fraga = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
        header('Location: ' . rtrim(konfig('bas_url'), '/') . '/' . $slug . $vag . ($fraga !== '' ? '?' . $fraga : ''), true, 302);
        exit;
    }

    if (preg_match('~^/p/([A-Za-z0-9]{4,16})$~', $vag, $m)) {
        sida_lapp($m[1]);
        exit;
    }
    if (preg_match('~^/test(/\d{1,2})?$~', $vag)) {
        till('/'); // familjetestet är borttaget (2026-12-19): gamla länkar går till tipsets startsida
    }
    // Egna quiz: en QR-kod per quiz, /<tips>/q/<kod>
    if (preg_match('~^/q/([a-z0-9]{6,12})/bild/([a-f0-9]{16}\.jpg)$~', $vag, $m)) {
        sida_quizbild($m[1], $m[2]);
    }
    if (preg_match('~^/q/([a-z0-9]{6,12})(?:/(registrera|start|betald|spela|resultat|storbild))?$~', $vag, $m)) {
        match ($m[2] ?? '') {
            '' => sida_quiz($m[1]),
            'registrera' => sida_quiz_registrera($m[1]),
            'start' => $metod === 'POST' ? quiz_starta($m[1]) : till('/q/' . $m[1]),
            'betald' => sida_quiz_betald($m[1]),
            'spela' => sida_quiz_spela($m[1]),
            'resultat' => sida_quiz_resultat($m[1]),
            'storbild' => sida_quiz_storbild($m[1]),
        };
        exit;
    }
    if (preg_match('~^/resultat(?:/(\d{4}-\d{2}-\d{2}))?$~', $vag, $m)) {
        sida_resultat($m[1] ?? null);
        exit;
    }
    match ($vag) {
        '/' => sida_start_hem(),
        '/registrera' => sida_registrera(),
        '/karta' => sida_karta(),
        '/redo' => sida_redo(),
        '/betala' => sida_betala(),
        '/betald' => sida_betald(),
        '/avslut' => sida_avslut(),
        '/ikapp' => sida_ikapp(),
        '/logga-in' => sida_logga_in(),
        '/in' => sida_in(),
        '/logga-ut' => sida_logga_ut(),
        '/mina-sidor' => sida_mina_sidor(),
        '/villkor' => sida_villkor(),
        '/donationer' => sida_donationer(),
        '/avregistrera' => sida_avregistrera(),
        '/manifest.webmanifest' => sida_manifest(),
        '/api/svar' => $metod === 'POST' ? api_svar() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/visa' => $metod === 'POST' ? api_visa() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/bild' => $metod === 'POST' ? api_bild() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/push' => $metod === 'POST' ? api_push() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/quiz/nasta' => $metod === 'POST' ? api_quiz_nasta() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/quiz/visa' => $metod === 'POST' ? api_quiz_visa() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/quiz/svar' => $metod === 'POST' ? api_quiz_svar() : json_svar(['fel' => 'POST krävs'], 405),
        '/api/quiz/topplista' => api_quiz_topplista(),
        '/api/quiz/bilder' => api_quiz_bilder(),
        '/api/quiz/bild' => $metod === 'POST' ? api_quiz_bild() : json_svar(['fel' => 'POST krävs'], 405),
        default => felsida(404, 'Sidan finns inte', 'Adressen finns inte. <a href="' . url('/') . '">Till startsidan</a>.'),
    };
} catch (Throwable $e) {
    logg('FEL ' . $vag . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (str_starts_with($vag, '/api/')) {
        json_svar(['fel' => 'Något gick fel på servern. Försök igen.'], 500);
    }
    echo '<p style="font-family:sans-serif;padding:2em">Något gick fel. Försök igen om en stund.</p>';
    if (konfig('testlage')) {
        // Bara i testläget: visa felet direkt, så att det går att felsöka utan att hämta loggen.
        echo '<pre style="padding:0 2em;white-space:pre-wrap;color:#b00020">' . h(get_class($e) . ': ' . $e->getMessage()
            . "\n" . str_replace(dirname(__DIR__), '', $e->getFile()) . ':' . $e->getLine()) . '</pre>';
    }
}
