<?php
// Pulls Al-Rakah Al-Shamaliyah (Dammam) listings from Haraj into listings.json.
// Run by a Plesk scheduled task (HTTP call with ?key=...) or from the CLI.
declare(strict_types=1);
set_time_limit(900);

$KEY = 'rk7Qm2vX9pLz4N';
if (PHP_SAPI !== 'cli' && ($_GET['key'] ?? '') !== $KEY) { http_response_code(403); exit; }
header('Content-Type: text/plain; charset=utf-8');

$UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131 Safari/537.36';
$areas = ['الراكة الشمالية', 'الراكه الشماليه', 'الراكة', 'الراكه'];
$kinds = ['', 'شقة', 'شقه', 'شقق', 'استوديو', 'استديو', 'غرفة', 'غرفه', 'ملحق', 'سكن عزاب',
          'شقة للايجار', 'شقة مفروشة', 'غرفة للايجار', 'شقة عوائل', 'شقة عزاب'];
$queries = [];
foreach ($areas as $a) foreach ($kinds as $k) $queries[trim("$k $a")] = 1;
$queries = array_merge(array_keys($queries), ['الراكة الدمام', 'الراكه الدمام']);

function fetch(string $url, string $ua): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => ['Accept-Language: ar,en']]);
    $h = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($h !== false && $code === 200) ? $h : null;
}

function items(string $html): array {
    $out = [];
    preg_match_all('~<script[^>]*application/ld\+json[^>]*>(.*?)</script>~s', $html, $m);
    foreach ($m[1] as $block) {
        $d = json_decode($block, true);
        if (!is_array($d)) continue;
        $lst = $d['itemListElement'] ?? ($d['mainEntity']['itemListElement'] ?? []);
        foreach ($lst as $el) {
            $it = $el['item'] ?? [];
            if (!empty($it['url']) && ($it['@type'] ?? '') === 'RealEstateListing') $out[] = $it;
        }
    }
    return $out;
}

function classify(string $t): string {
    if (preg_match('/استوديو|استديو|ستوديو|studio/iu', $t)) return 'استوديو';
    if (preg_match('/(^|\s)غرف[هة](\s|$)|غرف[هة] للا?يجار|سكن عزاب|ملحق/u', $t)
        && !preg_match('/غرف[هة]? وصال|غرفتين|\d\s*غرف/u', $t)) return 'غرفة / ملحق';
    if (preg_match('/شق[هة]|شقق|دور|apartment/iu', $t)) return 'شقة';
    if (preg_match('/فيلا|فله|فلة|تاون|دوبلكس/u', $t)) return 'فيلا / دوبلكس';
    if (preg_match('/ارض|أرض/u', $t)) return 'أرض';
    return 'أخرى';
}
function kindOf(string $title, string $txt): string { $k = classify($title); return $k !== 'أخرى' ? $k : classify($txt); }
function deal(string $t): string {
    $rent = preg_match('/للايجار|للإيجار|ايجار|إيجار|Rent/u', $t);
    if (preg_match('/للبيع|بيع|Sale/u', $t) && !$rent) return 'بيع';
    return $rent ? 'إيجار' : 'غير محدد';
}
function price(string $t): ?float {
    $t = strtr($t, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
    if (!preg_match('/سعر الوحدة:\s*([\d,\.]+)/u', $t, $m)
        && !preg_match('/(?:الإيجار|الايجار|السعر|بسعر)\D{0,15}(\d[\d,\.]{2,})/u', $t, $m)
        && !preg_match('/(\d[\d,\.]{3,})\s*(?:ريال|الف|ألف|rs|sar)/iu', $t, $m)) return null;
    $v = (float)str_replace(',', '', $m[1]);
    return ($v >= 300 && $v <= 50000000) ? $v : null;
}
function field(string $t, string $name): ?string { return preg_match('/' . $name . ':\s*([^\n]+)/u', $t, $m) ? trim($m[1]) : null; }

$seen = [];
foreach ($queries as $q) {
    $html = fetch('https://haraj.com.sa/search/' . rawurlencode($q) . '/', $UA);
    if ($html === null) { echo "fail $q\n"; sleep(2); continue; }
    $got = items($html); $new = 0;
    foreach ($got as $it) {
        if (!preg_match('~/(\d{8,})/~', $it['url'], $mm)) continue;
        $id = $mm[1];
        if (isset($seen[$id])) continue;
        $name = (string)($it['name'] ?? ''); $desc = (string)($it['description'] ?? ''); $txt = "$name\n$desc";
        if (!preg_match('/راك[ةه]/u', $txt)) continue;
        if (preg_match('/الراك[ةه] الجنوبي/u', $txt) && !preg_match('/الراك[ةه] الشمالي/u', $txt)) continue;
        $new++;
        $seen[$id] = [
            'id' => $id, 'source' => 'حراج', 'url' => $it['url'], 'title' => $name,
            'kind' => kindOf($name, $txt), 'deal' => deal($txt),
            'wanted' => (bool)preg_match('/^\s*(مطلوب|ابي|ابغى|ابحث|ادور|محتاج|نبحث)/u', $name),
            'price' => price($txt), 'area' => field($desc, 'مساحة العقار'), 'rooms' => field($desc, 'عدد الغرف'),
            'furnished' => (preg_match('/مفروش/u', $txt) && !preg_match('/غير مفروش/u', $txt)) ? 'مفروش' : null,
            'posted' => $it['datePosted'] ?? null, 'updated' => $it['dateModified'] ?? null,
            'image' => is_array($it['image'] ?? null) ? ($it['image'][0] ?? null) : null,
            'desc' => mb_substr($desc, 0, 1500),
        ];
    }
    echo "$q: " . count($got) . " items, $new new\n";
    sleep(2);
}

// Keep listings seen in earlier runs (search only shows the newest), drop ones older than 60 days.
$file = __DIR__ . '/listings.json';
$old = is_file($file) ? (json_decode((string)file_get_contents($file), true)['listings'] ?? []) : [];
$cut = gmdate('Y-m-d', time() - 60 * 86400);
foreach ($old as $o) if (!isset($seen[$o['id']]) && substr((string)($o['updated'] ?? $o['posted'] ?? ''), 0, 10) >= $cut) $seen[$o['id']] = $o;

if (count($seen) === 0) { echo "nothing fetched, keeping old file\n"; exit(1); }
$data = array_values($seen);
usort($data, fn($a, $b) => strcmp((string)($b['updated'] ?? ''), (string)($a['updated'] ?? '')));
$tmp = $file . '.tmp';
file_put_contents($tmp, json_encode(['generated' => gmdate('Y-m-d\TH:i:s\Z'), 'listings' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
rename($tmp, $file);
echo 'total ' . count($data) . "\n";
