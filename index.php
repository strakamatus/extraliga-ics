<?php
/**
 * Extraliga ICS – kalendáre zápasov Tipsport ligy pre každý klub
 * Zdroj: hockeyslovakia.sk (oficiálny web SZĽH)
 *
 *   /                 -> stránka so zoznamom klubov
 *   /snv.ics          -> ICS pre HK Spišská Nová Ves (kód tímu zo SZĽH)
 *   /all.ics          -> celá liga
 *   /snv.ics?short=1  -> v názve udalosti len kódy tímov (SNV – LMI), vhodné pre e-ink
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Konfigurácia
// ---------------------------------------------------------------------------
const SOURCE_URL   = 'https://www.hockeyslovakia.sk/sk/stats/results/1197/tipsport-liga'; // ID 1197 = sezóna 2026/27, novú sezónu treba prepísať
const SEASON_LABEL = 'Tipsport liga 2026/27';
const CACHE_DIR    = __DIR__ . '/cache';
const CACHE_TTL    = 4 * 3600;          // ako často sťahovať stránku SZĽH (sekundy)
const MATCH_LENGTH = 150;               // dĺžka udalosti v minútach
const LOCAL_TZ     = 'Europe/Bratislava';
const UID_DOMAIN   = 'extraliga.strakamatus.com';

// ---------------------------------------------------------------------------
// Načítanie zdroja s cache (pri chybe sa použije stará cache)
// ---------------------------------------------------------------------------
function fetchSource(): string
{
    // Lokálny test: php index.php team=SNV  s premennou SOURCE_FILE=/cesta/k/stranke.html
    $local = getenv('SOURCE_FILE');
    if ($local) {
        return (string) file_get_contents($local);
    }

    if (!is_dir(CACHE_DIR)) {
        mkdir(CACHE_DIR, 0755, true);
    }
    $cacheFile = CACHE_DIR . '/source.html';

    if (is_file($cacheFile) && time() - filemtime($cacheFile) < CACHE_TTL) {
        return (string) file_get_contents($cacheFile);
    }

    $ch = curl_init(SOURCE_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; ExtraligaICS/1.0; +https://' . UID_DOMAIN . ')',
        CURLOPT_ENCODING       => '',
    ]);
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (is_string($html) && $code === 200 && str_contains($html, 'fn-tap-row')) {
        file_put_contents($cacheFile, $html, LOCK_EX);
        return $html;
    }

    if (is_file($cacheFile)) {
        touch($cacheFile, time() - CACHE_TTL + 900); // skús znova o 15 min
        return (string) file_get_contents($cacheFile);
    }

    http_response_code(503);
    exit('Zdroj hockeyslovakia.sk nie je dostupný.');
}

// ---------------------------------------------------------------------------
// Parsovanie zápasov
// ---------------------------------------------------------------------------
function clean(?string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', (string) $s));
}

function parseMatches(string $html): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xp = new DOMXPath($dom);

    $rows = $xp->query("//tr[contains(concat(' ', normalize-space(@class), ' '), ' fn-tap-row ')]");
    $tz = new DateTimeZone(LOCAL_TZ);
    $matches = [];

    foreach ($rows as $tr) {
        $tds = $xp->query('./td', $tr);
        if ($tds->length < 5) {
            continue;
        }

        $number = clean($tds->item(0)->textContent);

        $homeCode = clean($xp->evaluate('string(.//span[contains(@class,"visible-xs")])', $tds->item(1)));
        $homeName = clean($xp->evaluate('string(.//span[contains(@class,"hidden-xs")])', $tds->item(1)));
        $awayCode = clean($xp->evaluate('string(.//span[contains(@class,"visible-xs")])', $tds->item(3)));
        $awayName = clean($xp->evaluate('string(.//span[contains(@class,"hidden-xs")])', $tds->item(3)));

        $info  = $tds->item(4);
        $date  = clean($xp->evaluate('string(.//div[contains(@class,"hidden-lg")])', $info));
        $time  = clean($xp->evaluate('string(.//div[contains(concat(" ", normalize-space(@class), " "), " hover-hide ") and not(contains(@class,"td-box"))])', $info));
        $venue = clean($xp->evaluate('string(.//div[contains(@class,"td-box")])', $info));

        $scores = $xp->query('.//div[contains(@class,"hidden-xs")]//span[@class="matchresult"]', $tds->item(2));
        $score = '';
        if ($scores->length === 2) {
            $a = clean($scores->item(0)->textContent);
            $b = clean($scores->item(1)->textContent);
            if ($a !== '' && $b !== '') {
                $score = "$a:$b";
            }
        }

        // ID zápasu z odkazu v riadku (preview alebo detail)
        $href = $xp->evaluate('string(.//a[contains(@href,"/match/")]/@href)', $tr);
        preg_match('~/match/(\d+)~', $href, $m);
        $matchId = $m[1] ?? ('n' . $number);

        $round = clean($xp->evaluate('string(preceding::h4[1])', $tr));
        $part  = clean($xp->evaluate('string(preceding::h2[1])', $tr));

        if (!preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $date) || $homeCode === '' || $awayCode === '') {
            continue;
        }
        if (!preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            $time = '00:00';
        }

        $start = DateTimeImmutable::createFromFormat('d.m.Y H:i', "$date $time", $tz);
        if (!$start) {
            continue;
        }

        $matches[] = [
            'id'       => $matchId,
            'number'   => $number,
            'start'    => $start,
            'homeCode' => $homeCode,
            'homeName' => $homeName,
            'awayCode' => $awayCode,
            'awayName' => $awayName,
            'venue'    => $venue,
            'score'    => $score,
            'round'    => $round,
            'part'     => $part,
            'url'      => $href ?: SOURCE_URL,
        ];
    }

    return $matches;
}

function teamsFrom(array $matches): array
{
    $teams = [];
    foreach ($matches as $m) {
        $teams[$m['homeCode']] = $m['homeName'];
        $teams[$m['awayCode']] = $m['awayName'];
    }
    asort($teams, SORT_LOCALE_STRING);
    return $teams;
}

// ---------------------------------------------------------------------------
// ICS výstup
// ---------------------------------------------------------------------------
function icsEscape(string $s): string
{
    return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $s);
}

function icsFold(string $line): string
{
    $out = '';
    while (strlen($line) > 75) {
        $cut = 75;
        while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
            $cut--; // nerozdeliť UTF-8 znak
        }
        $out .= substr($line, 0, $cut) . "\r\n ";
        $line = substr($line, $cut);
    }
    return $out . $line . "\r\n";
}

function outputIcs(array $matches, string $team, string $teamName, bool $short): void
{
    $utc = new DateTimeZone('UTC');
    $now = gmdate('Ymd\THis\Z');
    $calName = $team === 'ALL' ? SEASON_LABEL : "$teamName – " . SEASON_LABEL;

    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//' . UID_DOMAIN . '//Extraliga ICS//SK',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH',
        'X-WR-CALNAME:' . icsEscape($calName),
        'X-WR-TIMEZONE:' . LOCAL_TZ,
        'REFRESH-INTERVAL;VALUE=DURATION:PT4H',
        'X-PUBLISHED-TTL:PT4H',
    ];

    foreach ($matches as $m) {
        if ($team !== 'ALL' && $m['homeCode'] !== $team && $m['awayCode'] !== $team) {
            continue;
        }

        $home = $short ? $m['homeCode'] : $m['homeName'];
        $away = $short ? $m['awayCode'] : $m['awayName'];
        $summary = "$home – $away" . ($m['score'] !== '' ? " ({$m['score']})" : '');

        $start = $m['start']->setTimezone($utc);
        $end   = $start->modify('+' . MATCH_LENGTH . ' minutes');

        $desc = trim(implode("\n", array_filter([
            $m['part'] . ($m['round'] !== '' ? ', ' . $m['round'] : ''),
            $m['score'] !== '' ? 'Výsledok: ' . $m['score'] : null,
            $m['url'],
        ])));

        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:match-' . $m['id'] . '@' . UID_DOMAIN;
        $lines[] = 'DTSTAMP:' . $now;
        $lines[] = 'DTSTART:' . $start->format('Ymd\THis\Z');
        $lines[] = 'DTEND:' . $end->format('Ymd\THis\Z');
        $lines[] = 'SUMMARY:' . icsEscape($summary);
        if ($m['venue'] !== '') {
            $lines[] = 'LOCATION:' . icsEscape($m['venue']);
        }
        $lines[] = 'DESCRIPTION:' . icsEscape($desc);
        $lines[] = 'URL:' . $m['url'];
        $lines[] = 'END:VEVENT';
    }

    $lines[] = 'END:VCALENDAR';

    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="' . strtolower($team) . '.ics"');
    header('Cache-Control: public, max-age=3600');
    foreach ($lines as $l) {
        echo icsFold($l);
    }
}

// ---------------------------------------------------------------------------
// Stránka so zoznamom klubov
// ---------------------------------------------------------------------------
function outputIndex(array $teams): void
{
    $host = $_SERVER['HTTP_HOST'] ?? UID_DOMAIN;
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $all = ['ALL' => 'Celá liga'] + $teams;
    ?>
<!DOCTYPE html>
<html lang="sk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Extraliga do kalendára – <?= $h(SEASON_LABEL) ?></title>
<style>
  :root { color-scheme: light dark; --accent: #1d4ed8; }
  body { font-family: system-ui, sans-serif; max-width: 720px; margin: 2rem auto; padding: 0 1rem; line-height: 1.5; }
  h1 { margin-bottom: .2rem; }
  .sub { opacity: .7; margin-top: 0; }
  ul { list-style: none; padding: 0; }
  li { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: space-between;
       padding: .7rem 0; border-bottom: 1px solid rgba(128,128,128,.25); }
  .name { font-weight: 600; }
  .code { opacity: .6; font-size: .85em; margin-left: .4rem; }
  a.btn { display: inline-block; padding: .35rem .8rem; border-radius: 6px; background: var(--accent); color: #fff; text-decoration: none; font-size: .9em; }
  button { padding: .35rem .8rem; border-radius: 6px; border: 1px solid rgba(128,128,128,.5); background: transparent; color: inherit; cursor: pointer; font-size: .9em; }
  footer { margin-top: 2rem; font-size: .85em; opacity: .7; }
</style>
</head>
<body>
<h1>🏒 Extraliga do kalendára</h1>
<p class="sub"><?= $h(SEASON_LABEL) ?> · zápasy sa aktualizujú automaticky</p>
<ul>
<?php foreach ($all as $code => $name):
    $path = strtolower($code) . '.ics';
    $https = "https://$host/$path"; ?>
  <li>
    <span><span class="name"><?= $h($name) ?></span><span class="code"><?= $h($code) ?></span></span>
    <span>
      <a class="btn" href="webcal://<?= $h($host . '/' . $path) ?>">Pridať do kalendára</a>
      <button onclick="navigator.clipboard.writeText('<?= $h($https) ?>');this.textContent='Skopírované ✓'">Kopírovať URL</button>
    </span>
  </li>
<?php endforeach; ?>
</ul>
<footer>Dáta: <a href="<?= $h(SOURCE_URL) ?>">hockeyslovakia.sk</a> (SZĽH). Neoficiálna služba, termíny bez záruky.</footer>
</body>
</html>
<?php
}

// ---------------------------------------------------------------------------
// Router
// ---------------------------------------------------------------------------
if (PHP_SAPI === 'cli') {
    parse_str(implode('&', array_slice($argv, 1)), $_GET);
}

$matches = parseMatches(fetchSource());
$teams   = teamsFrom($matches);
$team    = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($_GET['team'] ?? '')));

if ($team === '') {
    outputIndex($teams);
} elseif ($team === 'ALL' || isset($teams[$team])) {
    outputIcs($matches, $team, $teams[$team] ?? '', !empty($_GET['short']));
} else {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Neznámy tím. Dostupné kódy: ALL, " . implode(', ', array_keys($teams));
}
