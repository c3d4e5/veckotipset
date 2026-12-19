<?php
// Kopiera till config.php och fyll i. config.php ska aldrig checkas in eller delas.
return [
    // Adressen sajten nås på. Byts när den riktiga domänen finns (t.ex. https://ronneby.veckotipset.se).
    'bas_url' => 'https://veckotipset.cedconab.se',

    // Kakans domän. Tom = bara aktuell värd. Med flera slingor på underdomäner: '.veckotipset.se'
    // så att en inloggning gäller alla slingor.
    'kak_doman' => '',

    // Slinga som används om värdnamnet inte finns i tabellen slinga_vardar.
    'standard_slinga' => 'ronneby',

    // Testläge: en banderoll visas, och betalningen hoppas över (vuxna låses upp direkt utan Swish).
    'testlage' => true,

    // Betalning: varje tips har eget Swish Handel-nummer och certifikat (admin → Inställningar → Swish) och
    // slås på av huvudadmin där. 'betalning' här används inte längre.
    'betalning' => 'test',
    'swish' => [
        'api_url' => 'https://cpc.getswish.net/swish-cpcapi/api/', // produktion; MSS-test: https://mss.cpc.getswish.net/swish-cpcapi/api/
        'ca' => '',               // Swish rotcertifikat (.pem), gemensamt för alla tips
    ],

    'db' => [
        'host' => 'localhost',
        'namn' => '',
        'anvandare' => '',
        'losen' => '',
    ],

    // Avsändare för mejl (inloggningslänkar, adminkoder, lördagsutskick). Domänen måste vara verifierad hos e-posttjänsten.
    'epost_fran' => 'noreply@veckotipset.cedconab.se',
    // E-posttjänst: 'brevo' (Brevos API, kräver API-nyckel) eller 'mail' (serverns mail(), fungerar bara om
    // avsändardomänens e-post ligger på samma webbhotell)
    'epost_tjanst' => 'brevo',
    'epost_api_nyckel' => '', // Brevo → SMTP & API → API Keys
    'epost_fran_namn' => 'Ronneby-tipset',

    // Admin-inloggning kräver engångskod via e-post utöver lösenord. Sätt false bara om mejlen inte går fram.
    'admin_engangskod' => true,

    // Hemlig nyckel för schemalagda jobb (/jobb?nyckel=...) och för sociala medier-agenten (/api/sammanstallning?nyckel=...)
    'jobb_nyckel' => 'BYT-TILL-LÅNG-SLUMPAD-STRÄNG',
    'api_nyckel' => 'BYT-TILL-EN-ANNAN-LÅNG-SLUMPAD-STRÄNG',

    // Engångsnyckel för install.php. Ta bort install.php när installationen är klar.
    'install_nyckel' => 'BYT-TILL-EN-TREDJE-SLUMPAD-STRÄNG',

    // Landsuppslag för geografifrågor av typen "rätt land" (OpenStreetMap Nominatim)
    'nominatim_url' => 'https://nominatim.openstreetmap.org/reverse',
    'nominatim_kontakt' => '', // e-post till ansvarig, skickas i User-Agent enligt Nominatims villkor

    'organisation' => 'Organisationens namn',
    'tidszon' => 'Europe/Stockholm',
];
